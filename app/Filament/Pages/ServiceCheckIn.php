<?php

namespace App\Filament\Pages;

use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\ExtraService;
use App\Models\ServiceEntry;
use App\Support\PhoneNumber;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

// Staff at a controlled extra service pick it once, then scan normal ticket QRs.
class ServiceCheckIn extends Page implements HasForms
{
    use HasPageShield;
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-ticket';

    protected static string|\UnitEnum|null $navigationGroup = 'Booking Management';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.service-check-in';

    public ?array $data = ['code' => null];

    // In the URL, so each station can bookmark its own service.
    #[Url(as: 'service')]
    public ?int $serviceId = null;

    /** @var array{status: string, title: string, body: string}|null */
    public ?array $scanResult = null;

    #[Locked]
    public ?int $lastEntryId = null;

    /** @var array<int, string> attendee id => label, when a mobile number has several bookings that may enter */
    #[Locked]
    public array $candidates = [];

    public function mount(): void
    {
        $this->form->fill(['code' => null]);
    }

    public function getTitle(): string
    {
        return __('service_check_in.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('service_check_in.title');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label(__('service_check_in.code'))
                    ->placeholder(__('service_check_in.code_placeholder'))
                    ->autofocus()
                    ->extraInputAttributes([
                        'autocomplete' => 'off',
                        // On touch devices, focusing after every camera scan would pop the keyboard over the camera.
                        'x-on:refocus-code-input.window' => "\$nextTick(() => window.matchMedia('(pointer: fine)').matches && \$el.focus())",
                    ]),
            ])
            ->statePath('data');
    }

    /** @return Collection<int, ExtraService> controlled services of events that are not over */
    #[Computed]
    public function services(): Collection
    {
        return ExtraService::with('event')
            ->where('requires_checkin', true)
            ->whereHas('event', fn ($query) => $query->where('end_date', '>=', today()->subDay())) // overnight slots end the next morning
            ->orderBy('event_id')->orderBy('id')
            ->get()->keyBy('id');
    }

    public function updatedServiceId(): void
    {
        $this->scanResult = null;
        $this->lastEntryId = null;
        $this->candidates = [];
    }

    public function search(): void
    {
        $code = strtoupper(Booking::codeFromScan((string) ($this->data['code'] ?? '')));
        $this->data['code'] = null;
        $this->dispatch('refocus-code-input');

        if ($code === '') {
            return;
        }

        $this->lastEntryId = null;
        $this->candidates = [];
        $service = $this->services->get($this->serviceId);

        if (! $service) {
            $this->report('danger', __('service_check_in.refusals.choose_service'));

            return;
        }

        // Units belong to the booking, so its own reference (older tickets' QR) works like any of its tickets.
        // A service sold later has no tickets: its reference stands for the booking it was sold to.
        $booking = Booking::where('booking_reference', $code)->first();
        $attendee = BookingAttendee::where('ticket_number', $code)->first()
            ?? ($booking?->parentBooking ?? $booking)?->attendees()->first();

        if (! $attendee) {
            $matches = $this->attendeesByMobile($code, $service);
            $admissible = $matches->filter(fn (BookingAttendee $match) => $service->refusalFor($match->booking) === null);

            if ($admissible->count() > 1) {
                $this->candidates = $admissible->mapWithKeys(fn (BookingAttendee $match) => [
                    $match->id => $match->getFullName().' — '.$match->booking->booking_reference.' — '.$this->usage($service, $match),
                ])->all();
                $this->report('warning', __('service_check_in.choose_booking'));

                return;
            }

            // With none admissible, today's booking gives the most useful reason.
            $attendee = $admissible->first() ?? $matches->sortByDesc(fn (BookingAttendee $match) => $match->booking->isValidNow())->first();
        }

        $this->admit($service, $attendee, $code);
    }

    public function chooseCandidate(int $attendeeId): void
    {
        $service = $this->services->get($this->serviceId);

        if (! $service || ! isset($this->candidates[$attendeeId])) {
            return;
        }

        $this->candidates = [];
        $this->admit($service, BookingAttendee::find($attendeeId));
        $this->dispatch('refocus-code-input');
    }

    /** @return Collection<int, BookingAttendee> one per booking of the service's event */
    private function attendeesByMobile(string $typed, ExtraService $service): Collection
    {
        // An unknown ticket number can hold enough digits to look like a phone number.
        $phone = preg_match('/[A-Z]/i', $typed) ? null : PhoneNumber::normalize($typed);

        if (! $phone) {
            return collect();
        }

        return BookingAttendee::with('booking.timeSlot')
            ->whereIn('phone', [$phone, '+'.$phone, PhoneNumber::local($phone)]) // older rows were saved as typed
            ->whereHas('booking', fn ($query) => $query->where('event_id', $service->event_id))
            ->orderBy('id')
            ->get()->unique('booking_id');
    }

    private function usage(ExtraService $service, BookingAttendee $attendee): string
    {
        return __('service_check_in.used', [
            'used' => $service->usedBy($attendee->booking),
            'bought' => $service->boughtBy($attendee->booking),
        ]);
    }

    private function admit(ExtraService $service, ?BookingAttendee $attendee, string $code = ''): void
    {
        $result = $attendee ? $service->admit($attendee) : 'not_found';

        if ($result instanceof ServiceEntry) {
            $this->lastEntryId = $result->id;
            $this->report('success', __('service_check_in.allowed'), $attendee->getFullName().' — '.$this->usage($service, $attendee));

            return;
        }

        // A ticket of another event is reported like an unknown one, without the customer's name.
        $this->report('danger', __("service_check_in.refusals.{$result}"), $result === 'not_found' ? $code : $attendee->getFullName());
    }

    // Takes back the entry just made, for a scan by mistake.
    public function undo(): void
    {
        if ($this->lastEntryId) {
            ServiceEntry::whereKey($this->lastEntryId)->delete();
        }

        $this->lastEntryId = null;
        $this->scanResult = null;
    }

    /** @return array{sold: int, entered: int} for today's tickets of the chosen service */
    public function today(): array
    {
        $today = today()->format('Y-m-d');

        return ExtraService::checkInFigures($today, $today)[$this->serviceId] ?? ['sold' => 0, 'entered' => 0];
    }

    private function report(string $status, string $title, string $body = ''): void
    {
        $this->scanResult = compact('status', 'title', 'body');
        $this->dispatch('scan-result', status: $status);
    }
}
