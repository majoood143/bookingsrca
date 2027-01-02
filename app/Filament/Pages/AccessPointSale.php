<?php

namespace App\Filament\Pages;

use App\Exceptions\SaleException;
use App\Models\AccessPoint;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Printing\ThermalPrintService;
use App\Services\StaffBookingService;
use App\Services\StaffCollections;
use App\Support\MessagingSettings;
use App\Support\PhoneNumber;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * The full-screen page staff sell from at an access point: tickets and services for one
 * customer, paid in cash or by card. It only collects input; StaffBookingService::createSale()
 * prices, checks and saves. Printing and check-in follow the sale and can never undo it.
 */
class AccessPointSale extends Page
{
    use HasPageShield;

    private const SESSION_KEY = 'access_point_id';

    private const SALES_STEP = 20;

    // Asked per ticket when the event's kiosk settings require them. Photo uploads are not taken here.
    private const PERSONAL_FIELDS = [
        'date_of_birth' => ['date', 'before_or_equal:today'],
        'gender' => ['in:male,female'],
        'nationality' => ['string', 'max:100'],
        'identity_number' => ['string', 'max:50'],
        'passport_number' => ['string', 'max:50'],
    ];

    // What each ticket channel needs to reach the customer.
    public const CONTACT = ['message' => 'phone', 'email' => 'email'];

    private const BLANK_CUSTOMER = ['name' => '', 'phone' => '', 'email' => ''];

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-ticket';

    protected static ?int $navigationSort = 1;

    protected static string $layout = 'filament-panels::components.layout.base';

    protected string $view = 'filament.pages.access-point-sale';

    #[Locked]
    public ?int $accessPointId = null;

    // Shows today's sales instead of the order.
    public bool $recent = false;

    #[Locked]
    public int $salesShown = self::SALES_STEP;

    // "Already has a ticket": sells only services, to the booking whose ticket was scanned.
    public bool $hasTicket = false;

    // What the camera partial fills before it calls search().
    public ?array $data = ['code' => null];

    /** @var array{status: string, title: string, body: string}|null shown under the camera */
    #[Locked]
    public ?array $scanResult = null;

    #[Locked]
    public ?int $ownerId = null;

    public ?int $eventId = null;

    public string $date = '';

    public ?int $slotId = null;

    /** @var array<int, int> ticket type id => how many */
    public array $quantities = [];

    /** @var array<int, int> service id => how many */
    public array $services = [];

    public array $customer = self::BLANK_CUSTOMER;

    /** @var array<int, array<string, string>> one per ticket, in order */
    public array $personal = [];

    public string $method = 'cash';

    public string $cashPart = '';

    public string $cashReceived = '';

    public string $reference = '';

    public bool $checkIn = true;

    public bool $print = false;

    public array $channels = ['message' => false, 'email' => false];

    #[Locked]
    public string $saleToken = '';

    // The total on the staff member's screen; a different price at confirm refuses the sale.
    #[Locked]
    public float $shownTotal = 0;

    #[Locked]
    public ?int $bookingId = null;

    /** @var array<string, string> 'check_in' / 'print' => 'done' | 'failed' */
    #[Locked]
    public array $results = [];

    #[Locked]
    public ?string $problem = null;

    #[Locked]
    public bool $canSellAnyway = false;

    // The panel that gives the customer the event's public booking page.
    public bool $sharing = false;

    public string $sharePhone = '';

    /** @var array{status: string, to: string}|null how the last link went: 'sent', 'link_queued', 'link_failed' or 'link_demo' */
    #[Locked]
    public ?array $linkResult = null;

    private bool $choicesGone = false;

    public static function getNavigationGroup(): ?string
    {
        return __('booking.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('access_point.sale.title');
    }

    public function getTitle(): string
    {
        return __('access_point.sale.title');
    }

    public function mount(): void
    {
        $this->saleToken = (string) Str::uuid();
        $points = $this->accessPoints;
        $point = $points->firstWhere('id', session(self::SESSION_KEY)) ?? ($points->count() === 1 ? $points->first() : null);

        if ($point) {
            $this->chooseAccessPoint($point->id);
        }
    }

    // Something chosen may have gone off sale since the last request. Say so, instead of
    // letting it vanish from the order.
    public function hydrate(): void
    {
        if (! ($this->hasTicket ? $this->ownerId : $this->eventId) || ! $this->point || $this->bookingId) {
            return;
        }

        $gone = (! $this->hasTicket && ! $this->event)
            || array_diff_key(array_filter($this->quantities), $this->ticketTypes->keyBy('id')->all())
            || array_diff_key(array_filter($this->services), $this->extraServices->keyBy('id')->all());

        if ($gone) {
            $this->choicesGone = true;
            $this->refuse(new SaleException('event_unavailable'));
        }
    }

    public function dehydrate(): void
    {
        $this->shownTotal = $this->total();
    }

    // ── Choices ─────────────────────────────────────────────────────────────

    #[Computed]
    public function accessPoints(): Collection
    {
        return AccessPoint::active()->orderBy('id')->get();
    }

    #[Computed]
    public function point(): ?AccessPoint
    {
        return $this->accessPoints->firstWhere('id', $this->accessPointId);
    }

    #[Computed]
    public function events(): Collection
    {
        return Event::published()->upcoming()
            ->where('booking_type', '!=', Event::BOOKING_TYPE_TIME_RENTAL)
            ->when($this->point?->event_id, fn ($query, $id) => $query->whereKey($id))
            ->whereHas('timeSlots', fn ($query) => $this->onSaleHere($query))
            ->orderBy('start_date')
            ->get();
    }

    #[Computed]
    public function event(): ?Event
    {
        return $this->events->firstWhere('id', $this->eventId);
    }

    /** @return Collection<int, TimeSlot> the day's times still on sale, each with its places `left` */
    #[Computed]
    public function slots(): Collection
    {
        if (! $this->event) {
            return collect();
        }

        return $this->onSaleHere(TimeSlot::where('event_id', $this->eventId))
            ->where('date', $this->date)
            ->withSum(['bookings as held_quantity' => fn ($query) => $query->holdingCapacity()], 'quantity')
            ->orderBy('start_time')
            ->get()
            ->filter(fn (TimeSlot $slot) => $slot->getSalesEndDateTime()->isFuture())
            ->each(fn (TimeSlot $slot) => $slot->setAttribute('left', max(0, $slot->max_attendees - (int) $slot->held_quantity)))
            ->values();
    }

    #[Computed]
    public function ticketTypes(): Collection
    {
        return $this->event?->ticketTypes()->orderBy('id')->get()
            ->filter(fn (TicketType $type) => $type->isAvailable(0) && $this->event->sellsOn($type, $this->date))
            ->values() ?? collect();
    }

    #[Computed]
    public function extraServices(): Collection
    {
        $event = $this->saleEvent();
        // For a ticket already bought, the day it is for.
        $date = $this->hasTicket ? $this->owner?->event_date->format('Y-m-d') : $this->date;

        return $event?->extraServices()->orderBy('id')->get()
            ->filter(fn (ExtraService $service) => $service->isAvailable(0) && $event->sellsOn($service, $date))
            ->values() ?? collect();
    }

    // The event being sold: for a ticket that is already bought it may have nothing left on sale itself.
    public function saleEvent(): ?Event
    {
        return $this->hasTicket ? $this->owner?->event : $this->event;
    }

    private function onSaleHere(Builder $slots): Builder
    {
        return $slots->sellable()->where('date', '>=', today()->format('Y-m-d'))->whereIn('booking_channel', ['both', 'kiosk']);
    }

    public function chooseAccessPoint(?int $id): void
    {
        if ($id !== null && ! $this->accessPoints->contains('id', $id)) {
            return;
        }

        session([self::SESSION_KEY => $id]);
        $this->accessPointId = $id;
        $this->problem = null;
        $this->forgetTicket();
        unset($this->point, $this->events, $this->event);
        $this->print = $this->canPrint() && $this->point->print_by_default;
        $this->checkIn = $this->point?->check_in_by_default ?? true;
        $this->chooseEvent($this->event?->id ?? ($this->events->count() === 1 ? $this->events->first()->id : null));
    }

    public function chooseEvent(?int $id): void
    {
        $this->eventId = $this->events->contains('id', $id) ? $id : null;
        $this->quantities = $this->services = $this->personal = [];
        $this->closeShare();
        unset($this->event, $this->ticketTypes, $this->extraServices);
        $this->chooseDate(today()->format('Y-m-d'));

        // Nothing left today: go to the first day that sells.
        if ($this->eventId && $this->slots->isEmpty()) {
            $next = $this->onSaleHere(TimeSlot::where('event_id', $this->eventId))->where('date', '>', $this->date)->min('date');
            if ($next) {
                $this->chooseDate(Carbon::parse($next)->format('Y-m-d'));
            }
        }
    }

    public function chooseDate(string $date): void
    {
        $day = rescue(fn () => Carbon::createFromFormat('!Y-m-d', $date), report: false);
        $this->date = ($day && $day->gte(today()) ? $day : today())->format('Y-m-d');
        unset($this->slots, $this->ticketTypes, $this->extraServices);
        // What the new day doesn't sell leaves the order, and a dropped ticket's services with it.
        $this->quantities = array_intersect_key($this->quantities, $this->ticketTypes->keyBy('id')->all());
        if (! $this->hasTicket) {
            $this->services = array_map(
                fn ($count) => min($count, $this->ticketCount()),
                array_intersect_key($this->services, $this->extraServices->keyBy('id')->all()),
            );
        }
        $this->slotId = $this->slots->count() === 1 ? $this->slots->first()->id : null;
    }

    public function chooseSlot(int $id): void
    {
        $this->slotId = $this->slots->contains('id', $id) ? $id : $this->slotId;
        $this->canSellAnyway = false;
    }

    public function changeQuantity(int $typeId, int $by): void
    {
        $this->quantities[$typeId] = $this->clamp(($this->quantities[$typeId] ?? 0) + $by);
        $this->canSellAnyway = false;

        // As on the website: at most one of each service per ticket.
        foreach ($this->services as $id => $count) {
            $this->services[$id] = min($count, $this->ticketCount());
        }
    }

    public function changeService(int $serviceId, int $by): void
    {
        $this->services[$serviceId] = min($this->clamp(($this->services[$serviceId] ?? 0) + $by), $this->mostOf($serviceId));
    }

    // One of each service per ticket, less what a ticket they already have came with.
    public function mostOf(int $serviceId): int
    {
        return $this->hasTicket
            ? ($this->owner ? $this->extraServices->firstWhere('id', $serviceId)?->allowanceFor($this->owner) ?? 0 : 0)
            : $this->ticketCount();
    }

    // shortcut: 100 tickets per sale, raise it if a group ever needs more in one booking.
    private function clamp(mixed $count): int
    {
        return max(0, min(100, (int) $count));
    }

    /** @return array<int, int> only what this event sells: the browser can send any id */
    private function chosen(array $counts, Collection $offered): array
    {
        return $offered->mapWithKeys(fn ($item) => [$item->id => $this->clamp($counts[$item->id] ?? 0)])->filter()->all();
    }

    public function ticketCount(): int
    {
        return array_sum($this->chosen($this->quantities, $this->ticketTypes));
    }

    /** @return list<array{name: string, count: int, amount: float}> */
    public function lines(): array
    {
        return collect([[$this->quantities, $this->ticketTypes], [$this->services, $this->extraServices]])
            ->flatMap(fn ($pair) => collect($this->chosen(...$pair))->map(function (int $count, int $id) use ($pair) {
                $item = $pair[1]->firstWhere('id', $id);

                return ['name' => $item->name, 'count' => $count, 'amount' => round($item->price * $count, 3)];
            })->values())
            ->all();
    }

    public function total(): float
    {
        return round(array_sum(array_column($this->lines(), 'amount')), 3);
    }

    // ── Already has a ticket ────────────────────────────────────────────────

    #[Computed]
    public function owner(): ?Booking
    {
        return $this->ownerId ? Booking::with(['event', 'timeSlot', 'attendees.ticketType'])->find($this->ownerId) : null;
    }

    public function updatedHasTicket(): void
    {
        $this->nextCustomer();
    }

    // The camera and the typed form both come here.
    public function search(): void
    {
        abort_unless(static::canAccess(), 403);

        $code = trim((string) ($this->data['code'] ?? ''));

        if (! $this->hasTicket || ! $this->point || $this->bookingId || $code === '') {
            return;
        }

        $this->forgetTicket();

        try {
            $this->ownerId = app(StaffBookingService::class)->findTicketBooking($this->point, $code)->id;
        } catch (SaleException $e) {
            $this->scanResult = ['status' => 'danger', 'title' => $e->getMessage(), 'body' => $code];
        }

        $this->dispatch('scan-result', status: $this->ownerId ? 'success' : 'danger');
    }

    public function forgetTicket(): void
    {
        $this->reset('data', 'scanResult', 'ownerId', 'services', 'problem');
        unset($this->owner, $this->extraServices);
    }

    // ── Customer and payment ────────────────────────────────────────────────

    // A phone or email that was just given is there to be used.
    public function updatedCustomer(mixed $value, ?string $key): void
    {
        $channel = array_flip(self::CONTACT)[$key] ?? null;

        if ($channel) {
            $this->channels[$channel] = filled($value) && in_array($channel, $this->offeredChannels(), true);
        }
    }

    /** @return list<string> */
    public function offeredChannels(): array
    {
        return MessagingSettings::ticketChannels();
    }

    /** @return list<string> the channels this sale will use */
    public function chosenChannels(): array
    {
        return array_values(array_filter($this->offeredChannels(), fn ($channel) => (bool) ($this->channels[$channel] ?? false)));
    }

    public function requires(string $field): bool
    {
        // Only the event's own kiosk settings: the general ones would slow down every sale.
        $settings = $this->event?->fieldVisibilityOverridesFor('kiosk');

        return ! $this->hasTicket && $settings !== null && $settings["show_{$field}"] && $settings["require_{$field}"];
    }

    /** @return list<string> */
    public function personalFields(): array
    {
        return array_values(array_filter(array_keys(self::PERSONAL_FIELDS), $this->requires(...)));
    }

    public function cashDue(): float
    {
        return match ($this->method) {
            'visa' => 0.0,
            'split' => self::amount($this->cashPart) ?? 0.0,
            default => $this->total(),
        };
    }

    public function change(): float
    {
        return max(0, round((self::amount($this->cashReceived) ?? $this->cashDue()) - $this->cashDue(), 3));
    }

    // "7.5", "7,500" and "٧٫٥" are the same money; null when it is not an amount.
    private static function amount(string $typed): ?float
    {
        $plain = strtr(trim((string) PhoneNumber::toAscii($typed)), [',' => '.', '٫' => '.', '،' => '.']);

        return preg_match('/^\d{1,6}(\.\d{1,3})?$/', $plain) ? (float) $plain : null;
    }

    // The first thing that stops this sale, or null. The button says it.
    public function missing(): ?string
    {
        $total = $this->total();
        $paid = $total > 0;

        return match (true) {
            $this->hasTicket && ! $this->owner => 'scan',
            $this->hasTicket && $this->lines() === [] => 'service',
            ! $this->hasTicket && ! $this->eventId => 'event',
            ! $this->hasTicket && ! $this->slotId => 'time',
            ! $this->hasTicket && $this->ticketCount() === 0 => 'ticket',
            $paid && $this->method === 'split' && filled($this->cashPart) && self::amount($this->cashPart) === null,
            $paid && $this->method !== 'visa' && filled($this->cashReceived) && self::amount($this->cashReceived) === null => 'amount',
            $paid && $this->method === 'split' && ($this->cashDue() <= 0 || $this->cashDue() >= $total) => 'split',
            $paid && $this->method !== 'visa' && filled($this->cashReceived) && self::amount($this->cashReceived) < $this->cashDue() => 'cash_received',
            $paid && $this->method !== 'cash' && blank($this->reference) && BookingSetting::visaReferenceRequired() => 'reference',
            $this->hasTicket => null,
            blank($this->customer['phone'] ?? '') && (in_array('message', $this->chosenChannels(), true) || $this->requires('phone')) => 'phone',
            blank($this->customer['email'] ?? '') && (in_array('email', $this->chosenChannels(), true) || $this->requires('email')) => 'email',
            default => null,
        };
    }

    #[Computed]
    public function repeatedReference(): ?string
    {
        return $this->method === 'cash' ? null : StaffBookingService::bookingWithReference($this->reference)?->booking_reference;
    }

    // Kept for a minute: every tap redraws the page, and a sale or refund made here clears it.
    /** @return array{cash: float, visa: float} what this person holds from today */
    #[Computed(persist: true, seconds: 60)]
    public function myMoney(): array
    {
        $row = app(StaffCollections::class)->between(today(), today()->endOfDay(), auth()->id())->first();

        return ['cash' => $row['cash_to_hand_over'] ?? 0.0, 'visa' => $row['visa_net'] ?? 0.0];
    }

    // ── The sale ────────────────────────────────────────────────────────────

    public function confirm(bool $oversell = false): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->bookingId || $this->choicesGone) {
            return;
        }

        $this->problem = null;
        $this->canSellAnyway = false;

        if (! $this->point) {
            $this->refuse(new SaleException('inactive_point'));

            return;
        }

        if ($this->missing()) {
            return;
        }

        $this->validateDetails();
        $mayOversell = auth()->user()->can('Oversell:Booking');

        $payment = ['method' => $this->method, 'cash_part' => $this->cashDue(), 'reference' => $this->reference];

        try {
            $booking = $this->hasTicket ? app(StaffBookingService::class)->addServices(
                point: $this->point,
                ticketBooking: $this->owner,
                counts: $this->chosen($this->services, $this->extraServices),
                payment: $payment,
                expectedTotal: $this->shownTotal,
                saleToken: $this->saleToken,
            ) : app(StaffBookingService::class)->createSale(
                point: $this->point,
                data: ['event_id' => $this->eventId, 'time_slot_id' => $this->slotId, 'event_date' => $this->date],
                attendees: $this->attendees(),
                payment: $payment,
                expectedTotal: $this->shownTotal,
                saleToken: $this->saleToken,
                channels: $this->chosenChannels(),
                oversell: $oversell && $mayOversell,
            );
        } catch (SaleException $e) {
            $this->refuse($e);
            $this->canSellAnyway = $e->reason === 'sold_out' && $mayOversell && ! $this->hasTicket;

            return;
        }

        $this->bookingId = $booking->id;
        unset($this->booking, $this->slots, $this->myMoney);
    }

    // Says why, and puts choices that are no longer possible right.
    private function refuse(SaleException $e): void
    {
        match ($e->reason) {
            'inactive_point' => $this->chooseAccessPoint(null),
            'event_unavailable' => $this->hasTicket ? $this->forgetTicket() : $this->chooseEvent($this->eventId),
            'ticket_not_confirmed', 'ticket_wrong_date', 'ticket_other_event' => $this->forgetTicket(),
            'slot_closed' => $this->chooseDate($this->date),
            default => null,
        };

        $this->problem = $e->getMessage();
    }

    private function validateDetails(): void
    {
        $rules = [
            ...$this->contactRules('customer'),
            'reference' => ['nullable', 'string', 'max:255'],
            'method' => ['in:cash,visa,split'],
        ];

        for ($i = 0; $i < $this->ticketCount(); $i++) {
            foreach ($this->personalFields() as $field) {
                $rules["personal.{$i}.{$field}"] = ['required', ...self::PERSONAL_FIELDS[$field]];
            }
        }

        $this->validate($rules, attributes: collect($this->personalFields())
            ->mapWithKeys(fn ($field) => ["personal.*.{$field}" => __("access_point.sale.fields.{$field}")])
            ->put('customer.email', __('access_point.sale.fields.email'))
            ->all());
    }

    private function contactRules(string $prefix): array
    {
        return [
            "{$prefix}.name" => ['nullable', 'string', 'max:255'],
            "{$prefix}.phone" => ['nullable', 'string', fn (string $attribute, mixed $value, Closure $fail) => PhoneNumber::normalize($value) ?? $fail(__('access_point.sale.phone_invalid'))],
            "{$prefix}.email" => ['nullable', 'email', 'max:255'],
        ];
    }

    /** @return array<string, ?string> as saved on every ticket of the sale */
    private function contact(array $customer): array
    {
        return [
            'first_name' => trim((string) ($customer['name'] ?? '')) ?: __('access_point.sale.walk_in'),
            'last_name' => '',
            'phone' => PhoneNumber::normalize($customer['phone'] ?? null),
            'email' => trim((string) ($customer['email'] ?? '')),
        ];
    }

    /** @return list<array<string, mixed>> one per ticket, all under the one name and phone */
    private function attendees(): array
    {
        $contact = $this->contact($this->customer);

        $attendees = [];
        foreach ($this->chosen($this->quantities, $this->ticketTypes) as $typeId => $count) {
            for ($i = 0; $i < $count; $i++) {
                $personal = array_intersect_key($this->personal[count($attendees)] ?? [], array_flip($this->personalFields()));
                $attendees[] = $contact + ['ticket_type_id' => $typeId, 'extra_service_ids' => []] + $personal;
            }
        }

        // Services belong to the booking; the service counts them from any ticket.
        foreach ($this->chosen($this->services, $this->extraServices) as $id => $count) {
            array_push($attendees[0]['extra_service_ids'], ...array_fill(0, $count, $id));
        }

        return $attendees;
    }

    // ── After the sale ──────────────────────────────────────────────────────

    #[Computed]
    public function booking(): ?Booking
    {
        return $this->bookingId ? Booking::with(['event', 'timeSlot', 'attendees.ticketType', 'extraServices', 'payments'])->find($this->bookingId) : null;
    }

    public function canPrint(): bool
    {
        // Printer Settings switch the print agent on and off; this screen's own printing needs no agent.
        return $this->point?->has_printer
            && ($this->point->browser_print || filter_var(BookingSetting::get('printer.enabled', false), FILTER_VALIDATE_BOOL));
    }

    // Called by the confirmation once it is on screen: rendering tickets takes seconds.
    public function runAfterSale(): void
    {
        $booking = $this->booking;

        // A service added to a ticket they have: nothing to print, and they are already in.
        if ($booking?->parent_booking_id) {
            return;
        }

        if ($booking && $this->checkIn && $booking->event_date->isToday() && ! isset($this->results['check_in'])) {
            $refused = $booking->attendees->filter(fn (BookingAttendee $attendee) => $attendee->enter() !== null);
            $this->results['check_in'] = $refused->isEmpty() ? 'done' : 'failed';
            unset($this->booking);
        }

        if ($booking && $this->print && $this->canPrint() && ! isset($this->results['print'])) {
            $this->printTickets();
        }
    }

    public function printTickets(): void
    {
        if (! ($booking = $this->booking) || ! $this->canPrint()) {
            return;
        }

        $this->results['print'] = $this->sendToPrinter($booking) ? 'done' : 'failed';
    }

    private function sendToPrinter(Booking $booking): bool
    {
        try {
            $printing = app(ThermalPrintService::class);

            if ($this->point->browser_print) {
                $copies = $booking->attendees->flatMap(fn (BookingAttendee $attendee) => array_fill(0, $this->point->ticket_copies, $attendee));
                $this->dispatch('print-tickets', documents: [
                    $printing->attendeeTicketsHtml($booking, $copies),
                    ...($this->point->print_receipt ? [$printing->receiptHtml($booking)] : []),
                ]);
            } else {
                $printing->enqueueAttendeeTickets($booking, $this->accessPointId, $this->point->ticket_copies);

                if ($this->point->print_receipt) {
                    $printing->enqueueReceipt($booking, $this->accessPointId);
                }
            }

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    public function checkInAttendee(int $attendeeId): void
    {
        if ($this->booking) {
            $this->admitOne($this->booking, $attendeeId);
            unset($this->booking);
        }
    }

    private function admitOne(Booking $booking, int $attendeeId): void
    {
        $attendee = $booking->attendees->firstWhere('id', $attendeeId);

        if ($attendee && ! $attendee->checked_in && $booking->event_date->isToday()) {
            $attendee->enter();
        }
    }

    // Same event and time, everything about the customer cleared.
    public function nextCustomer(): void
    {
        $this->reset('quantities', 'services', 'customer', 'personal', 'method', 'cashPart', 'cashReceived', 'reference', 'channels', 'bookingId', 'results', 'problem', 'canSellAnyway');
        $this->resetValidation();
        $this->forgetTicket();
        $this->closeShare();
        $this->saleToken = (string) Str::uuid();
        unset($this->booking);

        if (! $this->slots->contains('id', $this->slotId)) {
            $this->chooseDate($this->date);
        }
    }

    // ── Booking link ────────────────────────────────────────────────────────

    /** The event's public booking page, or null when nothing is on sale there. */
    #[Computed]
    public function shareUrl(): ?string
    {
        return $this->event?->sellsOnline() ? route('event.booking', $this->event->slug) : null;
    }

    public function canSendLink(): bool
    {
        return app(CustomerMessenger::class)->canSend();
    }

    public function openShare(): void
    {
        $this->sharing = true;
        $this->sharePhone = (string) ($this->customer['phone'] ?? '');
    }

    public function closeShare(): void
    {
        $this->reset('sharing', 'sharePhone', 'linkResult');
        $this->resetValidation('sharePhone');
    }

    public function sendLink(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->linkResult = null;
        $this->resetValidation('sharePhone');

        if (! $this->shareUrl) {
            return;
        }

        if (! ($phone = PhoneNumber::normalize($this->sharePhone))) {
            $this->addError('sharePhone', __('access_point.sale.phone_invalid'));

            return;
        }

        // Counted before sending, so quick repeated taps count too.
        foreach (["booking-link-to:{$phone}" => 3, 'booking-link-by:'.auth()->id() => 30] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $this->addError('sharePhone', __('access_point.sale.link_limit'));

                return;
            }
            RateLimiter::hit($key, 600);
        }

        $result = app(CustomerMessenger::class)->send($phone, __('access_point.sale.link_message', [
            'event' => $this->event->title,
            'link' => $this->shareUrl,
        ]), 'booking_link');

        $this->linkResult = ['to' => $phone, 'status' => match (true) {
            ! $result->ok => 'link_failed',
            $result->demo => 'link_demo',
            $result->queuedLogId !== null => 'link_queued',
            default => 'sent',
        }];
    }

    // ── Recent sales ────────────────────────────────────────────────────────

    public function mayRefund(): bool
    {
        return auth()->user()->can('Refund:Booking');
    }

    // Today's sales this person may see and act on: their own, and for a supervisor everyone's at this access point.
    private function salesInReach(): Builder
    {
        return Booking::query()
            ->where('source', Booking::SOURCE_ACCESS_POINT)
            ->where('created_at', '>=', today())
            ->when(
                $this->mayRefund(),
                fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('access_point_id', $this->accessPointId)->orWhere('created_by', auth()->id())),
                fn (Builder $query) => $query->where('created_by', auth()->id()),
            );
    }

    public function showMoreSales(): void
    {
        $this->salesShown += self::SALES_STEP;
    }

    /** @return Collection<int, Booking> one more than is shown, when there are more */
    public function recentSales(): Collection
    {
        return $this->salesInReach()->with(['event', 'timeSlot', 'attendees.ticketType', 'extraServices', 'laterSales.extraServices', 'parentBooking.attendees', 'payments', 'createdBy'])->latest('id')->limit($this->salesShown + 1)->get();
    }

    private function openSale(int $bookingId): Booking
    {
        abort_unless(static::canAccess(), 403);

        return $this->salesInReach()->where('status', Booking::STATUS_CONFIRMED)->whereNull('parent_booking_id')->with('attendees')->find($bookingId) ?? abort(404);
    }

    public function admit(int $bookingId, int $attendeeId): void
    {
        $this->admitOne($this->openSale($bookingId), $attendeeId);
    }

    public function reprint(int $bookingId): void
    {
        $sale = $this->openSale($bookingId);

        if ($this->canPrint()) {
            $printed = $this->sendToPrinter($sale);
            $this->say($printed ? 'printing' : 'print_failed', $printed);
        }
    }

    public function resend(int $bookingId, array $channels): void
    {
        $sale = $this->openSale($bookingId);
        $channels = array_values(array_filter(
            array_intersect($this->offeredChannels(), $channels),
            fn (string $channel) => filled($sale->attendees->first()?->{self::CONTACT[$channel]}),
        ));

        if ($channels !== []) {
            $sale->sendConfirmationNotifications($channels);
            unset($this->booking);
            $this->say('resent');
        }
    }

    public function updateCustomer(int $bookingId, array $customer): bool
    {
        $sale = $this->openSale($bookingId);
        $this->resetValidation();
        Validator::make(['fix' => [$bookingId => $customer]], $this->contactRules("fix.{$bookingId}"), attributes: ["fix.{$bookingId}.email" => __('access_point.sale.fields.email')])->validate();

        $sale->correctContact($this->contact($customer));
        $this->say('saved');

        return true;
    }

    public function refundAction(): Action
    {
        return Action::make('refund')
            ->label(__('access_point.sale.refund'))
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('booking.modals.refund_heading'))
            ->modalDescription(__('booking.modals.refund_description'))
            ->schema([Textarea::make('reason')->label(__('booking.modals.refund_reason'))->rows(2)->maxLength(255)])
            ->visible(fn () => $this->mayRefund())
            ->action(function (array $data, array $arguments) {
                $sale = $this->salesInReach()->find((int) ($arguments['booking'] ?? 0)) ?? abort(404);

                try {
                    $refunded = $sale->status === Booking::STATUS_CONFIRMED && $sale->refund($data['reason'] ?? null);
                } catch (SaleException $e) {
                    Notification::make()->title($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                unset($this->myMoney, $this->slots);
                $this->say($refunded ? 'refunded' : 'already_refunded', $refunded);
            });
    }

    private function say(string $key, bool $ok = true): void
    {
        Notification::make()->title(__("access_point.sale.{$key}"))->status($ok ? 'success' : 'danger')->send();
    }

    public function switchLanguage(string $locale): void
    {
        if (in_array($locale, ['en', 'ar'], true)) {
            session(['locale' => $locale]);
            app()->setLocale($locale);
            $this->js("document.documentElement.lang = '{$locale}'; document.documentElement.dir = '".($locale === 'ar' ? 'rtl' : 'ltr')."'");
        }
    }
}
