<?php

namespace App\Filament\Pages;

use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Marcelorodrigo\FilamentBarcodeScannerField\Forms\Components\BarcodeInput;

class AttendeeCheckIn extends Page implements HasForms
{
    use HasPageShield;
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-qr-code';

    protected static string|\UnitEnum|null $navigationGroup = 'Booking Management';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.attendee-check-in';

    public ?array $data = ['code' => null];

    public ?Booking $booking = null;

    /** @var Collection<int, Booking>|null */
    public ?Collection $candidateBookings = null;

    /**
     * Live check-in progress for the event/date of the most recently loaded
     * booking. Kept populated across "Scan Another" so staff see a running
     * tally while working through a queue of attendees for the same event.
     *
     * @var array{event_id: int, event_date: string, event_title: array<string, string>, total: int, checked_in: int}|null
     */
    public ?array $eventStats = null;

    /**
     * Outcome of the last scan while the camera is on, shown as a large banner.
     *
     * @var array{status: string, title: string, body: string}|null
     */
    public ?array $scanResult = null;

    public function mount(): void
    {
        $this->form->fill(['code' => null]);
    }

    // The event is unknown until a ticket is scanned, so the camera opens when any current event may need it.
    public function usesCamera(): bool
    {
        return once(fn () => BookingSetting::get('checkin_mode', 'manual') === 'auto'
            || Event::where('checkin_mode', 'auto')
                ->where('status', 'published')
                ->where('end_date', '>=', today()->subDay()) // overnight slots end the next morning
                ->exists());
    }

    public function form(Schema $schema): Schema
    {
        $usesCamera = $this->usesCamera();

        // This page then has its own always-on camera, so it skips the field's one-shot scanner.
        $input = $usesCamera
            ? TextInput::make('code')
            : BarcodeInput::make('code')->afterStateUpdated(fn () => $this->search());

        return $schema
            ->components([
                $input
                    ->label(__('attendee_check_in.search.label'))
                    ->placeholder(__('attendee_check_in.search.placeholder'))
                    ->autofocus()
                    ->extraInputAttributes([
                        'autocomplete' => 'off',
                        // On touch devices, focusing after every camera scan would pop the keyboard over the camera.
                        'x-on:refocus-code-input.window' => $usesCamera
                            ? "\$nextTick(() => window.matchMedia('(pointer: fine)').matches && \$el.focus())"
                            : '$nextTick(() => $el.focus())',
                    ]),
            ])
            ->statePath('data')
            ->columns(2);
    }

    public function search(): void
    {
        $raw = Booking::codeFromScan((string) ($this->data['code'] ?? ''));

        if (mb_strlen($raw) < 4) {
            return;
        }

        $this->candidateBookings = null;
        $this->booking = null;
        $this->scanResult = null;

        $match = $this->resolveBooking($raw);

        if ($match instanceof Booking) {
            $this->loadBooking($match);

            // A result at this point is a refusal or a date warning staff must decide on.
            if ($this->usesCamera() && $this->booking && ! $this->scanResult) {
                $this->autoCheckIn(strtoupper($raw));
            }
        } elseif ($match instanceof Collection) {
            $this->candidateBookings = $match;
        } else {
            $this->report(
                'danger',
                __('attendee_check_in.notifications.not_found_title'),
                __('attendee_check_in.notifications.not_found_body'),
            );
        }

        $this->data['code'] = null;
        $this->dispatch('refocus-code-input');
    }

    // Admits the one attendee the code belongs to, under the same rules as the hall gates (GateController).
    protected function autoCheckIn(string $code): void
    {
        $booking = $this->booking;

        if (! in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN], true)) {
            $this->report('danger', __('attendee_check_in.notifications.not_confirmed_title'), $booking->booking_reference);

            return;
        }

        $automatic = $booking->event->checksInAutomatically();
        $attendee = $automatic ? $booking->attendees->firstWhere('ticket_number', $code) : null;

        if ($automatic && ! $attendee && $booking->booking_reference === $code && $booking->attendees->count() === 1) {
            $attendee = $booking->attendees->first();
        }

        if (! $attendee) {
            $this->report('warning', __('attendee_check_in.notifications.choose_attendee_title'), $booking->booking_reference);

            return;
        }

        $refusal = $attendee->enter((int) $booking->event->reentry_wait_minutes);

        $this->report(
            $refusal ? 'danger' : 'success',
            match ($refusal) {
                null => $attendee->checked_in
                    ? __('attendee_check_in.notifications.entry_added_title')
                    : __('attendee_check_in.notifications.checked_in_title'),
                'too_soon' => __('attendee_check_in.notifications.too_soon_title'),
                default => __('attendee_check_in.notifications.entry_limit_title'),
            },
            $attendee->getFullName(),
        );

        $booking->load('attendees.ticketType');
        $this->refreshEventStats($booking);
    }

    // With the camera on, the outcome is a banner and a sound; popups would pile up over the camera.
    protected function report(string $status, string $title, string $body, bool $persistent = false): void
    {
        if ($this->usesCamera()) {
            $this->scanResult = compact('status', 'title', 'body');
            $this->dispatch('scan-result', status: $status);

            return;
        }

        $notification = Notification::make()->status($status)->title($title)->body($body);

        if ($persistent) {
            $notification->persistent();
        }

        $notification->send();
    }

    /**
     * Resolves the scanned/typed code to a booking. Returns a single Booking for an
     * exact booking-reference or ticket-number match (both unique), a Collection of
     * candidate bookings when a phone number matches attendees across more than one
     * booking (ambiguous), or null when nothing matches.
     */
    protected function resolveBooking(string $raw): Booking|Collection|null
    {
        $code = strtoupper($raw);

        if ($booking = Booking::query()->where('booking_reference', $code)->first()) {
            return $booking;
        }

        if ($attendee = BookingAttendee::query()->where('ticket_number', $code)->first()) {
            return $attendee->booking;
        }

        $inputDigits = preg_replace('/\D+/', '', $raw);

        if ($inputDigits !== '' && strlen($inputDigits) >= 7) {
            // Country-code prefixes vary (attendees may or may not include one), so
            // compare only the last N digits, where N is the shorter of the two
            // numbers being compared, rather than a fixed-length suffix.
            $matchingBookingIds = BookingAttendee::query()
                ->whereNotNull('phone')
                ->get(['id', 'booking_id', 'phone'])
                ->filter(function (BookingAttendee $attendee) use ($inputDigits) {
                    $storedDigits = preg_replace('/\D+/', '', $attendee->phone);
                    $len = min(strlen($inputDigits), strlen($storedDigits));

                    return $len >= 7 && substr($inputDigits, -$len) === substr($storedDigits, -$len);
                })
                ->pluck('booking_id')
                ->unique();

            if ($matchingBookingIds->count() === 1) {
                return Booking::find($matchingBookingIds->first());
            }

            if ($matchingBookingIds->count() > 1) {
                return Booking::query()
                    ->with(['event', 'timeSlot', 'ticketType'])
                    ->whereIn('id', $matchingBookingIds)
                    ->get();
            }
        }

        return null;
    }

    public function selectCandidateBooking(int $bookingId): void
    {
        $booking = Booking::find($bookingId);
        $this->scanResult = null;

        if ($booking) {
            $this->loadBooking($booking);
        }

        $this->candidateBookings = null;
    }

    protected function loadBooking(Booking $booking): void
    {
        $booking->load(['event', 'timeSlot', 'ticketType', 'attendees.ticketType']);

        if ($booking->status === 'refunded') {
            $this->booking = null;
            $this->candidateBookings = null;

            $this->report(
                'danger',
                __('attendee_check_in.notifications.refunded_title'),
                __('attendee_check_in.notifications.refunded_body', ['reference' => $booking->booking_reference]),
                persistent: true,
            );

            return;
        }

        if (! $this->passesDateRestriction($booking)) {
            $this->booking = null;
            $this->candidateBookings = null;

            return;
        }

        $this->booking = $booking;
        $this->candidateBookings = null;
        $this->refreshEventStats($booking);
    }

    /**
     * Validates the booking's event date against the "Check-In Date
     * Restriction" general setting. Always surfaces a popup notification
     * when the scanned date doesn't match; in "block" mode it also refuses
     * to load the booking, in "warn" mode staff may still proceed.
     */
    protected function passesDateRestriction(Booking $booking): bool
    {
        if (! (bool) BookingSetting::get('checkin_date_restriction_enabled', false)) {
            return true;
        }

        if (! $booking->event_date) {
            return true;
        }

        $graceDays = (int) BookingSetting::get('checkin_date_grace_days', 0);
        $today = today();
        $eventDate = $booking->event_date->copy()->startOfDay();
        $diffDays = (int) (($eventDate->timestamp - $today->timestamp) / 86400);

        if (abs($diffDays) <= $graceDays) {
            return true;
        }

        $isFuture = $diffDays > 0;
        $bodyKey = $isFuture
            ? 'attendee_check_in.notifications.date_restricted_body_future'
            : 'attendee_check_in.notifications.date_restricted_body_past';
        $formattedDate = $eventDate->format('Y-m-d');

        $mode = BookingSetting::get('checkin_date_restriction_mode', 'block');

        if ($mode === 'warn') {
            $this->report(
                'warning',
                __('attendee_check_in.notifications.date_restricted_warning_title'),
                __($bodyKey, ['date' => $formattedDate]).' '.__('attendee_check_in.notifications.date_restricted_override_note'),
                persistent: true,
            );

            return true;
        }

        $this->report(
            'danger',
            __('attendee_check_in.notifications.date_restricted_title'),
            __($bodyKey, ['date' => $formattedDate]),
            persistent: true,
        );

        return false;
    }

    /**
     * Recomputes total vs. checked-in attendee counts across every
     * confirmed booking for the loaded booking's event + event date, so
     * staff see event-wide progress rather than just the scanned booking.
     */
    protected function refreshEventStats(Booking $booking): void
    {
        if (! filter_var(BookingSetting::get('checkin_show_event_progress', true), FILTER_VALIDATE_BOOL)) {
            $this->eventStats = null;

            return;
        }

        $totals = BookingAttendee::query()
            ->whereHas('booking', fn ($query) => $query
                ->where('event_id', $booking->event_id)
                ->where('event_date', $booking->event_date)
                ->whereIn('status', ['confirmed', 'checked_in']))
            ->selectRaw('count(*) as total, sum(case when checked_in then 1 else 0 end) as checked_in')
            ->first();

        $this->eventStats = [
            'event_id' => $booking->event_id,
            'event_date' => $booking->event_date->format('Y-m-d'),
            'event_title' => $booking->event?->getTranslations('title') ?? [],
            'total' => (int) ($totals->total ?? 0),
            'checked_in' => (int) ($totals->checked_in ?? 0),
        ];
    }

    public function toggleAttendee(int $attendeeId): void
    {
        if (! $this->booking) {
            return;
        }

        $attendee = $this->booking->attendees->firstWhere('id', $attendeeId);

        if (! $attendee) {
            return;
        }

        $checkingIn = ! $attendee->checked_in;
        $attendee->setCheckedIn($checkingIn);
        $this->scanResult = null;
        $this->booking->load('attendees.ticketType');
        $this->refreshEventStats($this->booking);

        Notification::make()
            ->success()
            ->title($checkingIn
                ? __('attendee_check_in.notifications.checked_in_title')
                : __('attendee_check_in.notifications.undo_title'))
            ->body($attendee->getFullName())
            ->send();
    }

    // Lets an already checked-in ticket in again, within the event's entry limit.
    public function addEntry(int $attendeeId): void
    {
        $attendee = $this->booking?->attendees->firstWhere('id', $attendeeId);

        if (! $attendee) {
            return;
        }

        $refused = $attendee->enter() !== null;
        $this->booking->load('attendees.ticketType');

        Notification::make()
            ->status($refused ? 'danger' : 'success')
            ->title($refused
                ? __('attendee_check_in.notifications.entry_limit_title')
                : __('attendee_check_in.notifications.entry_added_title'))
            ->body($attendee->getFullName())
            ->send();
    }

    public function checkInAll(): void
    {
        if (! $this->booking) {
            return;
        }

        $remaining = $this->booking->attendees->where('checked_in', false);

        if ($remaining->isEmpty()) {
            return;
        }

        $remaining->each->checkIn();

        $this->booking->load('attendees.ticketType');
        $this->refreshEventStats($this->booking);

        Notification::make()
            ->success()
            ->title(__('attendee_check_in.notifications.check_in_all_title'))
            ->body(__('attendee_check_in.notifications.check_in_all_body', ['count' => $remaining->count()]))
            ->send();
    }

    public function resetSearch(): void
    {
        $this->booking = null;
        $this->candidateBookings = null;
        $this->scanResult = null;
        $this->data['code'] = null;
        $this->dispatch('refocus-code-input');
    }

    public function getTitle(): string
    {
        return __('attendee_check_in.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('attendee_check_in.navigation.label');
    }
}
