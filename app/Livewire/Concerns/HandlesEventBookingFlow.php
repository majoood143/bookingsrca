<?php

namespace App\Livewire\Concerns;

use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\EventFieldVisibilitySetting;
use App\Models\ExtraService;
use App\Models\PromoCode;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Services\PromoCodeService;
use App\Services\SeatAllocationService;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Closure;
use Exception;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;

// Domain logic shared by every booking wizard screen (public web + kiosk):
// ticket/service quantity math, dependency validation, attendee building,
// and the stock-locked booking + attendee + extra-service creation that
// belongs inside one DB transaction. Payment routing (which gateway, or
// which kiosk hardware) stays in each consuming component.
trait HandlesEventBookingFlow
{
    // Needed for the per-attendee identity card / passport upload fields below.
    use WithFileUploads;

    // Nullable so a kiosk not pinned to one event can leave this unset until
    // the customer picks one (step 0) — Livewire would error dehydrating an
    // uninitialized typed property, so `null` is the safe default everywhere.
    // The web flow always receives it via route-model binding before mount().
    public ?Event $event = null;

    public $selectedDate = null;

    public $selectedSlot = null;

    // A special day (e.g. females only) the customer tapped and still has to confirm.
    public ?string $pendingDate = null;

    // Time rental: minutes the customer wants (one of the event's rental_durations);
    // $selectedSlot is then the first slot. Re-checked server-side on every use.
    public ?int $rentalDuration = null;

    /** @var array [ticket_type_id => qty] */
    public $ticketQuantities = [];

    /** @var array [ticket_type_id => remaining stock], snapshotted when the slot is selected */
    public $ticketTypeRemaining = [];

    /** @var int remaining capacity of the selected time slot, snapshotted when the slot is selected */
    public $slotRemainingCapacity = 0;

    /** @var array [ticket_type_id => [service_id => count_of_that_type's_tickets_with_the_service]] */
    public $ticketTypeServices = [];

    /** @var array of attendee data arrays (one per ticket across all types) */
    public $attendees = [];

    public bool $copyContactToAll = false;

    /** @var array attendee fields $copyContactToAll copies, from the event's settings */
    #[Locked]
    public array $copyFields = [];

    #[Locked]
    public $maxTickets;

    #[Locked]
    public $minTickets;

    // Field visibility from settings
    #[Locked]
    public bool $showFirstName = true;

    #[Locked]
    public bool $showLastName = true;

    #[Locked]
    public bool $showEmail = true;

    #[Locked]
    public bool $showPhone = true;

    #[Locked]
    public bool $showDateOfBirth = true;

    #[Locked]
    public bool $showGender = true;

    #[Locked]
    public bool $showNationality = true;

    #[Locked]
    public bool $showIdentityNumber = true;

    #[Locked]
    public int $maxAttendeeAge = 75;

    public bool $showSlotEndTime = true;

    // Passport/ID document fields — unlike the fields above, these have no
    // global BookingSetting default and are hidden unless an event explicitly
    // turns them on via a per-event/kiosk field-visibility override.
    #[Locked]
    public bool $showPassportNumber = false;

    #[Locked]
    public bool $showIdentityCardUpload = false;

    #[Locked]
    public bool $showPassportUpload = false;

    // Whether each shown field is required — independent of visibility so a
    // field can be shown but optional (defaults mirror the previous hardcoded
    // behavior: date of birth and nationality were never required).
    #[Locked]
    public bool $requireFirstName = true;

    #[Locked]
    public bool $requireLastName = true;

    #[Locked]
    public bool $requireEmail = true;

    #[Locked]
    public bool $requirePhone = true;

    #[Locked]
    public bool $requireDateOfBirth = false;

    #[Locked]
    public bool $requireGender = true;

    #[Locked]
    public bool $requireNationality = false;

    #[Locked]
    public bool $requireIdentityNumber = true;

    #[Locked]
    public bool $requirePassportNumber = false;

    #[Locked]
    public bool $requireIdentityCardUpload = false;

    #[Locked]
    public bool $requirePassportUpload = false;

    // Which per-event override scope applies to this component — "event_booking"
    // for the public web flow, "kiosk" for KioskBooking (overridden there). A
    // method rather than a property, since PHP forbids a trait property and
    // the composing class from disagreeing on a default value.
    protected function fieldVisibilityScope(): string
    {
        return 'event_booking';
    }

    // Per-kiosk, per-field replacement for the global BookingSetting
    // booking-rule values (min/max tickets, max attendee age, slot end
    // time). Empty everywhere except KioskBooking (overridden there), which
    // returns Kiosk::bookingRuleOverrides() — only the keys that kiosk has
    // individually enabled overriding for are present.
    protected function bookingRuleOverrides(): array
    {
        return [];
    }

    // Per-kiosk replacement for the event's booking-cutoff window. Null
    // everywhere except KioskBooking (overridden there), which returns
    // Kiosk::bookingCutoffOverride() when that kiosk has its own cutoff enabled.
    protected function bookingCutoffOverride(): ?array
    {
        return null;
    }

    // Whether remaining stock (slot capacity, ticket type quantity, extra
    // service quantity) blocks selection/booking. True everywhere except the
    // kiosk (overridden there): walk-in guests are never turned away by the
    // kiosk for lack of remaining spots — staff sees the resulting booking in
    // the admin panel and decides whether to accept the overbooking.
    protected function enforcesCapacity(): bool
    {
        return true;
    }

    // Terms and conditions
    #[Locked]
    public string $termsEn = '';

    #[Locked]
    public string $termsAr = '';

    public string $termsUrlEn = '';

    public string $termsUrlAr = '';

    public bool $agreedToTerms = false;

    public $step = 1;

    public $totalPrice = 0;

    // Promo code
    public string $promoCode = '';

    public ?int $promoCodeId = null;

    public float $discountAmount = 0;

    public ?string $promoMessage = null;

    public bool $promoApplied = false;

    // Per-request in-memory cache — not serialized by Livewire, so these are
    // refreshed each Livewire request but shared across all methods within it.
    private ?Collection $cachedTicketTypes = null;

    private ?Collection $cachedExtraServices = null;

    protected function loadedTicketTypes(): Collection
    {
        // A rental sells one hidden "Field rental" rate; it stands in for the ticket types.
        if ($this->isRentalFlow()) {
            return $this->cachedTicketTypes ??= new \Illuminate\Database\Eloquent\Collection([$this->event->rentalTicketType()->load('dependsOnMany')]);
        }

        return $this->cachedTicketTypes ??= $this->event->ticketTypes()->with('dependsOnMany')->where('is_active', true)->get()
            ->filter(fn (TicketType $type) => ! $this->selectedDate || $this->event->sellsOn($type, $this->selectedDate))->values();
    }

    protected function loadedExtraServices(): Collection
    {
        return $this->cachedExtraServices ??= $this->event->extraServices()->where('is_active', true)->get()
            ->filter(fn (ExtraService $service) => ! $this->selectedDate || $this->event->sellsOn($service, $this->selectedDate))->values();
    }

    public function rules(): array
    {
        $rules = [
            'selectedDate' => 'required',
            'selectedSlot' => 'required|exists:time_slots,id',
            'agreedToTerms' => ($this->termsEn || $this->termsAr) ? 'accepted' : 'nullable',
        ];

        foreach ($this->attendees as $i => $attendee) {
            $rules["attendees.$i.first_name"] = $this->showFirstName
                ? ($this->requireFirstName ? 'required' : 'nullable').'|string|max:255'
                : 'nullable';
            $rules["attendees.$i.last_name"] = $this->showLastName
                ? ($this->requireLastName ? 'required' : 'nullable').'|string|max:255'
                : 'nullable';
            $rules["attendees.$i.email"] = $this->showEmail
                ? ($this->requireEmail ? 'required' : 'nullable').'|email|max:255'
                : 'nullable';
            $rules["attendees.$i.phone"] = $this->showPhone
                ? [$this->requirePhone ? 'required' : 'nullable', 'string', fn (string $attribute, mixed $value, Closure $fail) => PhoneNumber::normalize($value) ?? $fail(__('event_booking.step5.phone_invalid'))]
                : 'nullable';
            $rules["attendees.$i.date_of_birth"] = $this->showDateOfBirth
                ? ($this->requireDateOfBirth ? 'required' : 'nullable')."|date|before_or_equal:today|after_or_equal:{$this->minBirthDate()}"
                : 'nullable';
            $rules["attendees.$i.gender"] = $this->showGender
                ? ($this->requireGender ? 'required' : 'nullable').'|in:male,female'
                : 'nullable';
            $rules["attendees.$i.nationality"] = $this->showNationality
                ? ($this->requireNationality ? 'required' : 'nullable').'|string|max:100'
                : 'nullable';
            $rules["attendees.$i.identity_number"] = $this->showIdentityNumber
                ? ($this->requireIdentityNumber ? 'required' : 'nullable').'|string|max:50'
                : 'nullable';
            $rules["attendees.$i.passport_number"] = $this->showPassportNumber
                ? ($this->requirePassportNumber ? 'required' : 'nullable').'|string|max:50'
                : 'nullable';
            $rules["attendees.$i.identity_card_upload"] = $this->showIdentityCardUpload
                ? [$this->requireIdentityCardUpload ? 'required' : 'nullable', 'image', 'max:5120']
                : 'nullable';
            $rules["attendees.$i.passport_upload"] = $this->showPassportUpload
                ? [$this->requirePassportUpload ? 'required' : 'nullable', 'image', 'max:5120']
                : 'nullable';
        }

        if ($this->selectedDate && ! $this->isRentalFlow() && $this->event?->admissionRules($this->selectedDate)) {
            foreach ($this->attendees as $i => $attendee) {
                $problems = $this->event->admissionProblems($this->selectedDate, $attendee);
                foreach (['gender', 'date_of_birth'] as $field) {
                    $rules["attendees.$i.$field"] = [
                        ...explode('|', $rules["attendees.$i.$field"]),
                        fn (string $attribute, mixed $value, Closure $fail) => isset($problems[$field]) ? $fail($problems[$field]) : null,
                    ];
                }
            }
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'attendees.*.date_of_birth.date' => __('event_booking.step5.date_of_birth_invalid'),
            'attendees.*.date_of_birth.after_or_equal' => __('event_booking.step5.date_of_birth_max_age', ['age' => $this->maxAttendeeAge]),
            'attendees.*.date_of_birth.before_or_equal' => __('event_booking.step5.date_of_birth_future'),
        ];
    }

    public function validationAttributes(): array
    {
        return [
            'selectedDate' => __('event_booking.step1.heading'),
            'selectedSlot' => __('event_booking.step2.heading'),
            'agreedToTerms' => __('event_booking.step5.terms_heading'),
            'attendees.*.first_name' => __('event_booking.step5.first_name'),
            'attendees.*.last_name' => __('event_booking.step5.last_name'),
            'attendees.*.email' => __('event_booking.step5.email_address'),
            'attendees.*.phone' => __('event_booking.step5.phone_number'),
            'attendees.*.date_of_birth' => __('event_booking.step5.date_of_birth'),
            'attendees.*.gender' => __('event_booking.step5.gender'),
            'attendees.*.nationality' => __('event_booking.step5.nationality'),
            'attendees.*.identity_number' => __('event_booking.step5.identity_number'),
            'attendees.*.passport_number' => __('event_booking.step5.passport_number'),
            'attendees.*.identity_card_upload' => __('event_booking.step5.identity_card_upload'),
            'attendees.*.passport_upload' => __('event_booking.step5.passport_upload'),
        ];
    }

    protected function minBirthDate(): string
    {
        return now()->subYears($this->maxAttendeeAge)->format('Y-m-d');
    }

    // Loads the global field-visibility/terms/ticket-limit settings shared by
    // every booking screen. Call from mount(); payment settings are loaded
    // separately by each component since they differ per screen.
    protected function loadBookingFieldSettings(): void
    {
        $this->maxTickets = BookingSetting::get('max_tickets_per_booking', 10);
        $this->minTickets = BookingSetting::get('min_tickets_per_booking', 1);

        $this->showFirstName = (bool) BookingSetting::get('show_first_name', true);
        $this->showLastName = (bool) BookingSetting::get('show_last_name', true);
        $this->showEmail = (bool) BookingSetting::get('show_email', true);
        $this->showPhone = (bool) BookingSetting::get('show_phone', true);
        $this->showDateOfBirth = (bool) BookingSetting::get('show_date_of_birth', true);
        $this->showGender = (bool) BookingSetting::get('show_gender', true);
        $this->showNationality = (bool) BookingSetting::get('show_nationality', true);
        $this->showIdentityNumber = (bool) BookingSetting::get('show_identity_number', true);
        $this->maxAttendeeAge = (int) BookingSetting::get('max_attendee_age_years', 75);
        $this->showSlotEndTime = (bool) BookingSetting::get('show_slot_end_time', true);

        // A kiosk may replace any subset of the global min/max tickets, max
        // attendee age, and slot-end-time values above for bookings made on
        // that device — each has its own independent override toggle, so
        // only the keys the kiosk actually overrides are present here
        // (pending_booking_expiry_minutes is applied separately by
        // CancelExpiredBookings, per booking).
        $ruleOverrides = $this->bookingRuleOverrides();

        if (array_key_exists('min_tickets_per_booking', $ruleOverrides)) {
            $this->minTickets = $ruleOverrides['min_tickets_per_booking'];
        }

        if (array_key_exists('max_tickets_per_booking', $ruleOverrides)) {
            $this->maxTickets = $ruleOverrides['max_tickets_per_booking'];
        }

        if (array_key_exists('max_attendee_age_years', $ruleOverrides)) {
            $this->maxAttendeeAge = $ruleOverrides['max_attendee_age_years'];
        }

        if (array_key_exists('show_slot_end_time', $ruleOverrides)) {
            $this->showSlotEndTime = $ruleOverrides['show_slot_end_time'];
        }

        // "Required" has no global setting today — showing a field implied
        // requiring it everywhere except date of birth and nationality.
        // Kept as the default here so global-only events behave exactly as
        // before; per-event overrides (below) can change this independently.
        $this->requireFirstName = true;
        $this->requireLastName = true;
        $this->requireEmail = true;
        $this->requirePhone = true;
        $this->requireDateOfBirth = false;
        $this->requireGender = true;
        $this->requireNationality = false;
        $this->requireIdentityNumber = true;

        // Passport/ID document fields have no global default at all — hidden
        // unless an event's per-flow override explicitly turns them on.
        $this->showPassportNumber = false;
        $this->requirePassportNumber = false;
        $this->showIdentityCardUpload = false;
        $this->requireIdentityCardUpload = false;
        $this->showPassportUpload = false;
        $this->requirePassportUpload = false;

        // An event-level override for this flow (event booking page vs kiosk)
        // fully replaces the global show/require values above for that flow only.
        $overrides = $this->event?->fieldVisibilityOverridesFor($this->fieldVisibilityScope());

        if ($overrides !== null) {
            $this->showFirstName = $overrides['show_first_name'];
            $this->requireFirstName = $overrides['require_first_name'];
            $this->showLastName = $overrides['show_last_name'];
            $this->requireLastName = $overrides['require_last_name'];
            $this->showEmail = $overrides['show_email'];
            $this->requireEmail = $overrides['require_email'];
            $this->showPhone = $overrides['show_phone'];
            $this->requirePhone = $overrides['require_phone'];
            $this->showDateOfBirth = $overrides['show_date_of_birth'];
            $this->requireDateOfBirth = $overrides['require_date_of_birth'];
            $this->showGender = $overrides['show_gender'];
            $this->requireGender = $overrides['require_gender'];
            $this->showNationality = $overrides['show_nationality'];
            $this->requireNationality = $overrides['require_nationality'];
            $this->showIdentityNumber = $overrides['show_identity_number'];
            $this->requireIdentityNumber = $overrides['require_identity_number'];
            $this->showPassportNumber = $overrides['show_passport_number'];
            $this->requirePassportNumber = $overrides['require_passport_number'];
            $this->showIdentityCardUpload = $overrides['show_identity_card_upload'];
            $this->requireIdentityCardUpload = $overrides['require_identity_card_upload'];
            $this->showPassportUpload = $overrides['show_passport_upload'];
            $this->requirePassportUpload = $overrides['require_passport_upload'];
        }

        // A day kept for a gender or an age needs those details, whatever the settings above say.
        $dayRules = $this->selectedDate ? $this->event?->admissionRules($this->selectedDate) ?? [] : [];
        if (isset($dayRules['gender'])) {
            $this->showGender = $this->requireGender = true;
        }
        if (array_diff_key($dayRules, ['gender' => true])) {
            $this->showDateOfBirth = true;
            $this->requireDateOfBirth = $this->requireDateOfBirth || isset($dayRules['min_age']) || isset($dayRules['max_age']);
        }

        // A field is booked by one person: name and phone, email optional, nothing else.
        if ($this->isRentalFlow()) {
            $this->showFirstName = $this->requireFirstName = true;
            $this->showLastName = $this->requireLastName = true;
            $this->showEmail = true;
            $this->requireEmail = false;
            $this->showPhone = true;
            $this->requirePhone = true;
            foreach (['DateOfBirth', 'Gender', 'Nationality', 'IdentityNumber', 'PassportNumber', 'IdentityCardUpload', 'PassportUpload'] as $field) {
                $this->{'show'.$field} = false;
                $this->{'require'.$field} = false;
            }
            $this->rentalDuration ??= min($this->event->rental_durations ?: [0]) ?: null;
        }

        // Only fields on the form can be copied.
        $this->copyFields = array_values(array_filter(
            $this->event?->fieldVisibilitySetting?->event_booking_copy_fields ?? EventFieldVisibilitySetting::DEFAULT_COPY_FIELDS,
            fn (string $field) => $this->{'show'.Str::studly($field)},
        ));

        // An event with its own terms & conditions (in either language)
        // fully replaces the global terms for that event's booking flow.
        $eventTermsEn = (string) ($this->event?->getTranslation('terms_and_conditions', 'en', false) ?? '');
        $eventTermsAr = (string) ($this->event?->getTranslation('terms_and_conditions', 'ar', false) ?? '');

        if (filled($eventTermsEn) || filled($eventTermsAr)) {
            $this->termsEn = $eventTermsEn;
            $this->termsAr = $eventTermsAr;
        } else {
            $this->termsEn = (string) BookingSetting::get('terms_en', '');
            $this->termsAr = (string) BookingSetting::get('terms_ar', '');
        }

        // Link to the full terms & conditions page shown next to the
        // agreement checkbox. Same event-overrides-global fallback as above,
        // checked independently since an event may set a link without
        // overriding the terms text (or vice versa).
        $eventTermsUrlEn = (string) ($this->event?->getTranslation('terms_url', 'en', false) ?? '');
        $eventTermsUrlAr = (string) ($this->event?->getTranslation('terms_url', 'ar', false) ?? '');

        if (filled($eventTermsUrlEn) || filled($eventTermsUrlAr)) {
            $this->termsUrlEn = $eventTermsUrlEn;
            $this->termsUrlAr = $eventTermsUrlAr;
        } else {
            $this->termsUrlEn = (string) BookingSetting::get('terms_url_en', '');
            $this->termsUrlAr = (string) BookingSetting::get('terms_url_ar', '');
        }
    }

    public function selectDate($date, bool $specialDayConfirmed = false)
    {
        $this->pendingDate = null;

        if (! in_array($date, $this->event->getBookableDates())) {
            session()->flash('error', __('That date is no longer available. Please choose another date.'));

            return;
        }

        if ($this->enforcesCapacity() && in_array($date, $this->event->getSoldOutDates())) {
            session()->flash('error', __('event_booking.step1.sold_out_error'));

            return;
        }

        // The kiosk only sells today, so it has no other day to offer: its banner says who today is for.
        if (! $specialDayConfirmed && ! $this->isKioskContext() && $this->event->specialDay($date)) {
            $this->pendingDate = $date;

            return;
        }

        $this->selectedDate = $date;
        $this->selectedSlot = null;
        // The day may ask for gender or date of birth.
        $this->loadBookingFieldSettings();

        // Coming back to change the day drops tickets and services the new day doesn't sell.
        $this->cachedTicketTypes = $this->cachedExtraServices = null;
        $this->ticketQuantities = array_intersect_key($this->ticketQuantities, $this->loadedTicketTypes()->keyBy('id')->all());
        $services = $this->loadedExtraServices()->keyBy('id')->all();
        $this->ticketTypeServices = array_map(fn ($counts) => array_intersect_key($counts, $services), $this->ticketTypeServices);
        $this->calculateTotal();

        // Sold per day: there is no time to choose, so take the day's slot and go to tickets.
        if ($this->event->dates_only) {
            $this->selectSlot($this->event->timeSlots()->sellable()->where('business_date', $date)->value('id'));

            return;
        }

        $this->step = 2;
    }

    public function selectSlot($slotId)
    {
        $slot = TimeSlot::where('event_id', $this->event->id)
            ->where('business_date', $this->selectedDate)
            ->find($slotId);

        if ($slot && $slot->is_active && $this->isBookingCutoffPassed($slot)) {
            session()->flash('error', $this->bookingCutoffMessage($slot));

            return;
        }

        if (! $slot || ! $this->isSlotBookable($slot)) {
            session()->flash('error', __('That time slot is no longer available. Please choose another.'));

            return;
        }

        if ($this->isRentalFlow()) {
            $this->selectRentalStart($slot);

            return;
        }

        $this->selectedSlot = $slotId;
        $this->slotRemainingCapacity = $slot->getRemainingCapacity();

        // Initialise quantities to 0 for each active ticket type, and snapshot
        // each type's remaining stock at the moment the customer starts picking
        // tickets, so the stepper can be capped without re-querying on every click.
        foreach ($this->loadedTicketTypes() as $type) {
            if (! array_key_exists($type->id, $this->ticketQuantities)) {
                $this->ticketQuantities[$type->id] = 0;
            }
            $this->ticketTypeRemaining[$type->id] = $type->getRemainingQuantity();
        }

        $this->step = 3;
    }

    // ── Time rental ─────────────────────────────────────────────────────────

    public function isRentalFlow(): bool
    {
        return (bool) $this->event?->isTimeRental();
    }

    protected function selectRentalStart(TimeSlot $start): void
    {
        if (! $this->rentalSlotIdsFrom($start)) {
            session()->flash('error', __('event_booking.rental.not_available'));

            return;
        }

        $this->selectedSlot = $start->id;
        $this->slotRemainingCapacity = 1;
        $this->ticketQuantities = [$this->event->rentalTicketType()->id => 1];
        $this->calculateTotal();
        $this->buildAttendees();
        $this->step = $this->hasExtraServices() ? 4 : 5;
    }

    // The slot ids of $rentalDuration starting at $start, or null when the run doesn't fit
    // (not an allowed duration, past closing, a slot taken, closed or past its cutoff).
    public function rentalSlotIdsFrom(TimeSlot $start): ?array
    {
        $slots = $this->event->rentalRunFrom($start, (int) $this->rentalDuration);

        if (! $slots || $slots->contains(fn (TimeSlot $slot) => ! $this->isSlotBookable($slot) || ! $slot->isAvailable(1))) {
            return null;
        }

        return $slots->pluck('id')->all();
    }

    // The run the customer picked, re-derived from the database.
    protected function rentalSlotIds(): array
    {
        $start = TimeSlot::where('event_id', $this->event->id)->where('business_date', $this->selectedDate)->find($this->selectedSlot);

        return ($start ? $this->rentalSlotIdsFrom($start) : null)
            ?? throw new Exception(__('event_booking.rental.not_available'));
    }

    // The picked run, in time order; empty while nothing valid is picked.
    protected function pickedRentalSlots(): Collection
    {
        if (! $this->isRentalFlow() || ! $this->selectedSlot) {
            return collect();
        }

        return TimeSlot::findMany(rescue(fn () => $this->rentalSlotIds(), [], false))
            ->sortBy(fn (TimeSlot $s) => $s->getStartDateTime())->values();
    }

    // Display only: the booking is priced again under lock by lockAndPriceRental().
    protected function rentalSlotsPrice(): float
    {
        $this->event->loadMissing('rentalPriceRules');

        return round($this->pickedRentalSlots()->sum(fn (TimeSlot $slot) => $this->event->rentalSlotPrice($slot)), 3);
    }

    // Summary lines for a rental: time range, rental price, paid now vs. at the field.
    public function rentalSummary(): ?array
    {
        $slots = $this->pickedRentalSlots();
        if ($slots->isEmpty()) {
            return null;
        }

        $payNow = $this->isKioskContext() ? $this->finalTotal() : $this->event->rentalDepositFor($this->finalTotal());

        return [
            'range' => BookingSetting::formatTime($slots->first()->start_time).' - '.$slots->last()->getEndTimeLabel(),
            'rental' => $this->rentalSlotsPrice(),
            'pay_now' => $payNow,
            'pay_at_field' => round($this->finalTotal() - $payNow, 3),
        ];
    }

    // Start slots on the grid where the chosen duration fits.
    public function rentalStartableSlotIds(Collection $slots): array
    {
        return $slots->filter(fn (TimeSlot $slot) => $this->rentalSlotIdsFrom($slot) !== null)->pluck('id')->all();
    }

    public function updatedRentalDuration(): void
    {
        $this->selectedSlot = null;
    }

    // Distinguishes the kiosk wizard from the public web wizard — both share
    // this trait, but only KioskBooking carries a bound $kiosk property.
    protected function isKioskContext(): bool
    {
        return property_exists($this, 'kiosk');
    }

    // A slot is bookable if it's active, allowed for the current channel
    // (online vs kiosk), its start datetime hasn't passed, and the event's
    // booking cutoff window (if configured) hasn't closed it yet.
    protected function isSlotBookable(TimeSlot $slot): bool
    {
        if (! $slot->is_active || (bool) $slot->is_all_day !== (bool) $this->event->dates_only) {
            return false;
        }

        if ($this->isKioskContext() ? ! $slot->isBookableAtKiosk() : ! $slot->isBookableOnline()) {
            return false;
        }

        if (! $slot->getSalesEndDateTime()->isFuture()) {
            return false;
        }

        return ! $this->isBookingCutoffPassed($slot);
    }

    // Friendly "closed N hours ago" message for a slot whose booking cutoff has passed.
    protected function bookingCutoffMessage(TimeSlot $slot): string
    {
        return __('event_booking.step2.booking_closed', [
            'time' => $this->bookingClosesAt($slot)->locale(app()->getLocale())->diffForHumans(),
        ]);
    }

    // A kiosk with its own booking-cutoff override replaces the event's
    // cutoff window for slot-close checks made on that device; otherwise
    // this defers to the event's own configured cutoff.
    protected function isBookingCutoffPassed(TimeSlot $slot): bool
    {
        if ($override = $this->bookingCutoffOverride()) {
            $closesAt = Event::cutoffClosesAtFor(
                $slot,
                Event::cutoffMinutesFor($override['enabled'], $override['value'], $override['unit'])
            );

            return $closesAt !== null && now()->gte($closesAt);
        }

        return $this->event->isBookingCutoffPassed($slot);
    }

    protected function bookingClosesAt(TimeSlot $slot): ?Carbon
    {
        if ($override = $this->bookingCutoffOverride()) {
            return Event::cutoffClosesAtFor(
                $slot,
                Event::cutoffMinutesFor($override['enabled'], $override['value'], $override['unit'])
            );
        }

        return $this->event->bookingClosesAt($slot);
    }

    // ── Quantity helpers ────────────────────────────────────────────────────

    public function incrementQuantity($typeId)
    {
        $current = $this->ticketQuantities[$typeId] ?? 0;
        $total = array_sum($this->ticketQuantities);
        $remaining = $this->ticketTypeRemaining[$typeId] ?? 0;

        // maxTickets/minTickets are a business policy (per-booking limit) and
        // stay enforced everywhere; remaining stock is real-world capacity,
        // which the kiosk deliberately ignores (see enforcesCapacity()).
        $withinStock = ! $this->enforcesCapacity() || ($current < $remaining && $total < $this->slotRemainingCapacity);

        if ($current < $this->maxTickets
            && $total < $this->maxTickets
            && $withinStock
        ) {
            $this->ticketQuantities[$typeId] = $current + 1;
            $this->calculateTotal();
        }
    }

    public function decrementQuantity($typeId)
    {
        $current = $this->ticketQuantities[$typeId] ?? 0;
        if ($current > 0) {
            $this->ticketQuantities[$typeId] = $current - 1;
            $this->clampServiceQuantities($typeId);

            // When a dependency drops to 0, zero out dependent ticket types that no
            // longer have any of their required dependencies selected (OR logic).
            if ($this->ticketQuantities[$typeId] === 0) {
                foreach ($this->loadedTicketTypes() as $type) {
                    $dependencyIds = $this->requiredTicketIds($type);

                    if (! in_array((int) $typeId, $dependencyIds)
                        || ($this->ticketQuantities[$type->id] ?? 0) <= 0
                    ) {
                        continue;
                    }

                    $stillSatisfied = collect($dependencyIds)
                        ->contains(fn ($id) => ($this->ticketQuantities[$id] ?? 0) > 0);

                    if (! $stillSatisfied) {
                        $this->ticketQuantities[$type->id] = 0;
                        $this->clampServiceQuantities($type->id);
                    }
                }
            }

            $this->calculateTotal();
        }
    }

    public function getTotalQuantity(): int
    {
        return (int) array_sum($this->ticketQuantities);
    }

    // ── Service quantity (per ticket type, how many of that type's tickets include each service) ──

    public function incrementServiceQty($typeId, $serviceId)
    {
        $typeQty = $this->ticketQuantities[$typeId] ?? 0;
        $current = $this->ticketTypeServices[$typeId][$serviceId] ?? 0;

        // A rental has one booker; extras (balls, rackets) are counted per booking.
        if ($current < ($this->isRentalFlow() ? (int) $this->maxTickets : $typeQty)) {
            $this->ticketTypeServices[$typeId][$serviceId] = $current + 1;
            $this->calculateTotal();
        }
    }

    public function decrementServiceQty($typeId, $serviceId)
    {
        $current = $this->ticketTypeServices[$typeId][$serviceId] ?? 0;

        if ($current > 0) {
            $this->ticketTypeServices[$typeId][$serviceId] = $current - 1;
            $this->calculateTotal();
        }
    }

    // Caps each service's selected count for a ticket type to its new (lower) quantity.
    protected function clampServiceQuantities($typeId): void
    {
        $qty = $this->ticketQuantities[$typeId] ?? 0;

        foreach ($this->ticketTypeServices[$typeId] ?? [] as $serviceId => $count) {
            if ($count > $qty) {
                $this->ticketTypeServices[$typeId][$serviceId] = $qty;
            }
        }
    }

    // ── Price calculation ───────────────────────────────────────────────────

    public function calculateTotal()
    {
        $this->totalPrice = 0;

        if ($this->isRentalFlow()) {
            $this->totalPrice = $this->rentalSlotsPrice();
        }

        $ticketTypes = $this->loadedTicketTypes()->keyBy('id');
        $extraServices = $this->loadedExtraServices()->keyBy('id');

        foreach ($this->ticketQuantities as $typeId => $qty) {
            if ($qty <= 0) {
                continue;
            }

            $ticketType = $ticketTypes[$typeId] ?? null;
            if ($ticketType) {
                $this->totalPrice += $ticketType->price * $qty;
            }

            foreach ($this->ticketTypeServices[$typeId] ?? [] as $serviceId => $count) {
                if ($count > 0 && isset($extraServices[$serviceId])) {
                    $this->totalPrice += $extraServices[$serviceId]->price * $count;
                }
            }
        }

        $this->recalculatePromoDiscount();
    }

    // Final amount the customer pays after the promo discount.
    public function finalTotal(): float
    {
        return max(0, (float) $this->totalPrice - $this->discountAmount);
    }

    // ── Promo code ───────────────────────────────────────────────────────────

    public function applyPromoCode(): void
    {
        $this->promoMessage = null;

        if (blank($this->promoCode)) {
            $this->promoMessage = __('promo.invalid_code');

            return;
        }

        // The first attendee's phone: a game winner's voucher only works with the winner's mobile.
        $result = app(PromoCodeService::class)->validate($this->promoCode, $this->event->id, (float) $this->totalPrice, $this->attendees[0]['phone'] ?? null, $this->selectedDate);

        if (! $result['valid']) {
            $this->promoApplied = false;
            $this->promoCodeId = null;
            $this->discountAmount = 0;
            $this->promoMessage = $result['message'];

            return;
        }

        $this->promoCodeId = $result['promo_code_id'];
        $this->discountAmount = $result['discount_amount'];
        $this->promoApplied = true;
        $this->promoMessage = $result['message'];
    }

    public function removePromoCode(): void
    {
        $this->promoCode = '';
        $this->promoCodeId = null;
        $this->discountAmount = 0;
        $this->promoApplied = false;
        $this->promoMessage = null;
    }

    // Re-derives the discount whenever totalPrice changes (ticket/service
    // quantity edits), and silently drops the code if it's no longer valid
    // (e.g. it expired or hit its usage limit while the customer was shopping).
    protected function recalculatePromoDiscount(): void
    {
        if (! $this->promoApplied || ! $this->promoCodeId) {
            return;
        }

        $promoCode = PromoCode::find($this->promoCodeId);

        if (! $promoCode || ! $promoCode->isValid($this->event->id)) {
            $this->removePromoCode();

            return;
        }

        if (! $promoCode->allowsDate($this->event->id, $this->selectedDate)) {
            $this->removePromoCode();
            $this->promoMessage = __('promo.code_other_day');

            return;
        }

        $this->discountAmount = $promoCode->calculateDiscount((float) $this->totalPrice);
    }

    // ── Attendee helpers ────────────────────────────────────────────────────

    protected function buildAttendees(): void
    {
        $newAttendees = [];

        foreach ($this->ticketQuantities as $typeId => $qty) {
            for ($i = 0; $i < $qty; $i++) {
                $newAttendees[] = [
                    'ticket_type_id' => $typeId,
                    'first_name' => '',
                    'last_name' => '',
                    'email' => '',
                    'phone' => '',
                    'date_of_birth' => null,
                    'gender' => null,
                    'nationality' => '',
                    'identity_number' => '',
                    'passport_number' => '',
                    'identity_card_upload' => null,
                    'passport_upload' => null,
                ];
            }
        }

        // Preserve data already entered for existing indices. Uploaded files
        // (TemporaryUploadedFile instances) are intentionally preserved the
        // same way as any other field here — Livewire keeps the temp upload
        // valid across requests within the same component lifecycle.
        foreach ($newAttendees as $i => &$attendee) {
            if (isset($this->attendees[$i])) {
                // The ticket type always follows the quantities, which may have changed since.
                $attendee = array_merge($attendee, Arr::except(array_intersect_key($this->attendees[$i], $attendee), 'ticket_type_id'));
            }
        }

        $this->attendees = $newAttendees;

        // Attendees added after going back must get the copied (read-only) values too.
        $this->updatedCopyContactToAll($this->copyContactToAll);
    }

    // When the checkbox is toggled, copy the event's chosen fields from attendee 0 to the rest
    public function updatedCopyContactToAll(bool $value): void
    {
        if ($value) {
            $this->copyFromFirstAttendee($this->copyFields);
        }
    }

    protected function copyFromFirstAttendee(array $fields): void
    {
        $source = array_intersect_key($this->attendees[0] ?? [], array_flip($fields));

        foreach ($this->attendees as $i => $attendee) {
            if ($i > 0) {
                $this->attendees[$i] = array_merge($attendee, $source);
            }
        }
    }

    // ── Navigation ──────────────────────────────────────────────────────────

    public function nextStep(): void
    {
        if ($this->step === 3) {
            if ($error = $this->ticketSelectionError()) {
                $this->addError('ticketQuantities', $error);

                return;
            }

            $this->buildAttendees();
            $this->step = $this->hasExtraServices() ? 4 : 5;

            return;
        }

        $this->step++;
    }

    // The tickets of which one must be bought with this one. None on a day that sells none of them,
    // when the admin allows this ticket on its own then.
    public function requiredTicketIds(TicketType $type): array
    {
        $ids = $type->dependsOnMany->pluck('id')->all();

        return $type->dependency_optional_by_day && $this->loadedTicketTypes()->whereIn('id', $ids)->isEmpty() ? [] : $ids;
    }

    // Min-ticket and dependency rules for the current selection, or null when
    // it's fine. Checked again in persistBooking(), since every public Livewire
    // method can be called without stepping through nextStep() first.
    protected function ticketSelectionError(): ?string
    {
        if ($closed = BookingSetting::bookingsClosedMessage()) {
            return $closed;
        }

        if ($this->getTotalQuantity() < $this->minTickets) {
            return __('Please select at least :n ticket(s).', ['n' => $this->minTickets]);
        }

        // Enforce ticket dependencies — at least one of the required
        // dependency ticket types must be selected (OR logic).
        foreach ($this->loadedTicketTypes() as $type) {
            $dependencyIds = $this->requiredTicketIds($type);

            if (empty($dependencyIds) || ($this->ticketQuantities[$type->id] ?? 0) <= 0) {
                continue;
            }

            $satisfied = collect($dependencyIds)
                ->contains(fn ($id) => ($this->ticketQuantities[$id] ?? 0) > 0);

            if (! $satisfied) {
                $parentNames = $this->loadedTicketTypes()
                    ->whereIn('id', $dependencyIds)
                    ->map(fn ($t) => $t->getTranslation('name', app()->getLocale()))
                    ->implode(', ');

                return __('event_booking.step3.dependency_required', [
                    'child' => $type->getTranslation('name', app()->getLocale()),
                    'parent' => $parentNames,
                ]);
            }
        }

        return null;
    }

    public function previousStep(): void
    {
        // Rentals have no ticket step: back from extras or details is the time grid.
        if ($this->isRentalFlow() && ($this->step === 4 || ($this->step === 5 && ! $this->hasExtraServices()))) {
            $this->step = 2;

            return;
        }

        if ($this->step === 5 && ! $this->hasExtraServices()) {
            $this->step = 3;

            return;
        }

        if ($this->step === 3 && $this->event->dates_only) {
            $this->step = 1;

            return;
        }

        if ($this->step > 1) {
            $this->step--;
        }
    }

    // Whether the event has any active extra services — step 4 is skipped when it doesn't.
    protected function hasExtraServices(): bool
    {
        return $this->loadedExtraServices()->isNotEmpty();
    }

    // Step 5 "Continue to Payment" — validate attendees and move to the payment step,
    // or confirm immediately when nothing is payable (e.g. only free ticket types).
    public function goToPaymentStep()
    {
        // The browser mirrors attendee 1 while typing (see booking-wizard-steps); this is the authoritative copy.
        $this->updatedCopyContactToAll($this->copyContactToAll);
        $this->validate();

        if ($this->finalTotal() <= 0) {
            return $this->submitBooking();
        }

        $this->step = 6;
    }

    // ── Booking persistence ─────────────────────────────────────────────────
    // Locks stock, creates the Booking + BookingAttendees + extra-service
    // pivots inside one DB transaction, and returns the created Booking.
    //
    // $resolveAttributes(float $ticketPrice, float $servicesPrice, float $discountAmount): array
    //     Called with the freshly recomputed (DB-locked) prices — returns the
    //     Booking attributes specific to the caller (source, payment_method, kiosk_id...).
    // $afterCreate(Booking $booking, float $ticketPrice, float $servicesPrice): void
    //     Runs inside the same transaction after the booking is persisted —
    //     e.g. deducting a kiosk wallet card's balance. Throwing here rolls
    //     back the whole booking, so a failed payment never leaves a stray row.
    protected function persistBooking(callable $resolveAttributes, ?callable $afterCreate = null): Booking
    {
        $rental = $this->isRentalFlow();
        $totalQty = $rental ? 1 : $this->getTotalQuantity();

        if ($totalQty === 0) {
            throw new Exception(__('Please select at least one ticket.'));
        }

        if ($error = $rental ? BookingSetting::bookingsClosedMessage() : $this->ticketSelectionError()) {
            throw new Exception($error);
        }

        // The browser holds the attendees: their tickets must be exactly the ones being paid for.
        $attendeeTickets = array_count_values(array_column($this->attendees, 'ticket_type_id'));
        if (! $rental && $attendeeTickets != array_filter($this->ticketQuantities)) {
            throw new Exception(__('event_booking.step3.changed'));
        }

        foreach ($rental ? [] : $this->attendees as $attendee) {
            if ($problems = $this->event->admissionProblems($this->selectedDate, $attendee, strict: true)) {
                throw new Exception(reset($problems));
            }
        }

        if (! in_array($this->selectedDate, $this->event->getBookableDates())) {
            throw new Exception(__('The selected date is no longer available. Please start over.'));
        }

        if ($rental) {
            $this->ticketQuantities = [$this->event->rentalTicketType()->id => 1];
        }
        $rentalSlotIds = $rental ? $this->rentalSlotIds() : [];

        return DB::transaction(function () use ($totalQty, $resolveAttributes, $afterCreate, $rental, $rentalSlotIds) {
            $checkSlot = function (TimeSlot $timeSlot) {
                if ($timeSlot->is_active && $this->isBookingCutoffPassed($timeSlot)) {
                    throw new Exception($this->bookingCutoffMessage($timeSlot));
                }

                if (! $this->isSlotBookable($timeSlot)) {
                    throw new Exception(__('Time slot is no longer available.'));
                }
            };

            // A field can't be shared, so rentals enforce capacity even at the kiosk.
            $allocation = $rental
                ? app(SeatAllocationService::class)->lockAndPriceRental(
                    eventId: $this->event->id,
                    timeSlotIds: $rentalSlotIds,
                    extraServiceCounts: array_filter($this->ticketTypeServices[array_key_first($this->ticketQuantities)] ?? []),
                    afterSlotsLocked: fn ($slots) => $slots->each($checkSlot),
                )
                : app(SeatAllocationService::class)->lockAndPrice(
                    timeSlotId: $this->selectedSlot,
                    eventId: $this->event->id,
                    ticketQuantities: $this->ticketQuantities,
                    extraServiceCounts: $this->ticketTypeServices,
                    enforceCapacity: $this->enforcesCapacity(),
                    extraTimeSlotConstraints: ['date' => $this->selectedDate],
                    afterSlotLocked: $checkSlot,
                );

            $ticketPrice = $allocation['ticketPrice'];
            $servicesPrice = $allocation['servicesPrice'];

            // Primary ticket type = first selected type (for backward-compat column)
            $primaryTypeId = collect($this->ticketQuantities)
                ->filter(fn ($q) => $q > 0)
                ->keys()
                ->first();

            // Re-validate the promo code against the DB-locked subtotal rather than
            // trusting the client-side discount, so a stale/expired/exhausted code
            // never slips through.
            $subtotal = $ticketPrice + $servicesPrice;
            $discountAmount = 0;
            $promoCodeId = null;

            if ($this->promoApplied && $this->promoCodeId) {
                $promoResult = app(PromoCodeService::class)->validate($this->promoCode, $this->event->id, $subtotal, $this->attendees[0]['phone'] ?? null, $this->selectedDate);

                if ($promoResult['valid']) {
                    $discountAmount = $promoResult['discount_amount'];
                    $promoCodeId = $promoResult['promo_code_id'];
                } elseif (($promoResult['reason'] ?? null) === 'restricted_mobile') {
                    // A winner's voucher whose phone was changed after applying it: stop rather
                    // than silently charging the full price.
                    throw new Exception($promoResult['message']);
                }
            }

            $total = max(0, $subtotal - $discountAmount);

            $booking = Booking::create(array_merge([
                'event_id' => $this->event->id,
                'time_slot_id' => $rental ? $allocation['timeSlots']->first()->id : $this->selectedSlot,
                'ticket_type_id' => $primaryTypeId,
                'event_date' => $this->selectedDate,
                'quantity' => $totalQty,
                'ticket_price' => $ticketPrice,
                'services_price' => $servicesPrice,
                'total_price' => $total,
                // Online rentals pay a deposit; the kiosk customer is on site and pays it all.
                'online_amount_due' => $rental && ! $this->isKioskContext() ? $this->event->rentalDepositFor($total) : null,
                'promo_code_id' => $promoCodeId,
                'discount_amount' => $discountAmount,
                'locale' => app()->getLocale(),
                'status' => 'pending',
                'payment_status' => 'pending',
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ], $resolveAttributes($ticketPrice, $servicesPrice, $discountAmount)));

            foreach ($allocation['slotPrices'] ?? [] as $slotId => $price) {
                $booking->timeSlots()->attach($slotId, ['price' => $price]);
            }

            // Create one BookingAttendee per ticket
            $ticketTypesById = $this->loadedTicketTypes()->keyBy('id');
            foreach ($this->attendees as $attendeeData) {
                $ticketType = $ticketTypesById[$attendeeData['ticket_type_id']] ?? null;

                // Document scans go on the private "local" disk, not the public
                // one used for QR codes/tickets — these are sensitive personal
                // documents and must never get a guessable public URL.
                $identityCardPath = null;
                if ($this->showIdentityCardUpload && ! empty($attendeeData['identity_card_upload'])) {
                    $identityCardPath = $attendeeData['identity_card_upload']->store('attendee-documents', 'local');
                }

                $passportPath = null;
                if ($this->showPassportUpload && ! empty($attendeeData['passport_upload'])) {
                    $passportPath = $attendeeData['passport_upload']->store('attendee-documents', 'local');
                }

                BookingAttendee::create([
                    'booking_id' => $booking->id,
                    'ticket_type_id' => $attendeeData['ticket_type_id'],
                    'ticket_price' => $rental ? $ticketPrice : ($ticketType?->price ?? 0),
                    'first_name' => $this->showFirstName ? ($attendeeData['first_name'] ?? '') : '',
                    'last_name' => $this->showLastName ? ($attendeeData['last_name'] ?? '') : '',
                    'email' => $this->showEmail ? ($attendeeData['email'] ?? '') : '',
                    'phone' => $this->showPhone ? ($attendeeData['phone'] ?? null) : null,
                    'date_of_birth' => $this->showDateOfBirth ? ($attendeeData['date_of_birth'] ?? null) : null,
                    'gender' => $this->showGender ? ($attendeeData['gender'] ?? null) : null,
                    'nationality' => $this->showNationality ? ($attendeeData['nationality'] ?? null) : null,
                    'identity_number' => $this->showIdentityNumber ? ($attendeeData['identity_number'] ?? null) : null,
                    'passport_number' => $this->showPassportNumber ? ($attendeeData['passport_number'] ?? null) : null,
                    'identity_card_path' => $identityCardPath,
                    'passport_path' => $passportPath,
                ]);
            }

            // Aggregate and attach extra services
            $extraServicesById = $this->loadedExtraServices()->keyBy('id');
            $aggregated = [];
            foreach ($this->ticketTypeServices as $typeId => $serviceCounts) {
                $qty = $this->ticketQuantities[$typeId] ?? 0;
                if ($qty <= 0 || empty($serviceCounts)) {
                    continue;
                }

                foreach ($serviceCounts as $serviceId => $count) {
                    if ($count <= 0) {
                        continue;
                    }

                    if (isset($aggregated[$serviceId])) {
                        $aggregated[$serviceId]['quantity'] += $count;
                    } else {
                        $service = $extraServicesById[$serviceId] ?? null;
                        $aggregated[$serviceId] = ['quantity' => $count, 'price' => $service?->price ?? 0];
                    }
                }
            }
            foreach ($aggregated as $serviceId => $pivot) {
                $booking->extraServices()->attach($serviceId, $pivot);
            }

            if ($afterCreate) {
                $afterCreate($booking, $ticketPrice, $servicesPrice);
            }

            return $booking;
        });
    }
}
