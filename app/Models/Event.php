<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Translatable\HasTranslations;

class Event extends Model
{
    use HasFactory, HasTranslations, LogsActivity;

    protected $fillable = [
        'title',
        'description',
        'slug',
        'location',
        'location_link',
        'organizer',
        'organizer_phone',
        'start_date',
        'end_date',
        'is_recurring',
        'recurring_days',
        'special_days',
        'show_day_filter',
        'image',
        'status',
        'password',
        'max_attendees',
        'dates_only',
        'daily_capacity',
        'entries_per_ticket',
        'reentry_wait_minutes',
        'checkin_mode',
        'gate_token',
        'booking_cutoff_enabled',
        'booking_cutoff_value',
        'booking_cutoff_unit',
        'timeline',
        'faq',
        'terms_and_conditions',
        'terms_url',
        'admission_policies',
        'promotional_video_url',
        'booking_type',
        'rental_slot_minutes',
        'rental_durations',
        'rental_opening_hours',
        'rental_base_price_per_hour',
        'rental_payment_mode',
        'rental_deposit_type',
        'rental_deposit_value',
    ];

    public const BOOKING_TYPE_TICKETS = 'tickets';

    public const BOOKING_TYPE_TIME_RENTAL = 'time_rental';

    public const RENTAL_PAYMENT_FULL = 'full';

    public const RENTAL_PAYMENT_DEPOSIT = 'deposit';

    // Who a special day is for. Names and notes: event.special_days.*; "custom" brings its own name.
    public const SPECIAL_DAY_TYPES = [
        'females' => ['icon' => '👩', 'color' => '#db2777'],
        'males' => ['icon' => '👨', 'color' => '#2563eb'],
        'kids' => ['icon' => '🧒', 'color' => '#f59e0b'],
        'families' => ['icon' => '👪', 'color' => '#059669'],
        'custom' => ['icon' => '⭐', 'color' => '#7c3aed'],
    ];

    // The days that are not special, as a ticket type's day_types names them.
    public const NORMAL_DAY = 'normal';

    protected $hidden = ['password', 'gate_token'];

    protected $translatable = ['title', 'description', 'location', 'organizer', 'timeline', 'terms_and_conditions', 'terms_url', 'admission_policies'];

    protected $casts = [
        'recurring_days' => 'array',
        'special_days' => 'array',
        'show_day_filter' => 'boolean',
        'start_date' => 'date',
        'end_date' => 'date',
        'is_recurring' => 'boolean',
        'dates_only' => 'boolean',
        'daily_capacity' => 'integer',
        'entries_per_ticket' => 'integer',
        'reentry_wait_minutes' => 'integer',
        'faq' => 'array',
        'booking_cutoff_enabled' => 'boolean',
        'booking_cutoff_value' => 'integer',
        'rental_slot_minutes' => 'integer',
        'rental_durations' => 'array',
        'rental_opening_hours' => 'array',
        'rental_base_price_per_hour' => 'decimal:3',
        'rental_deposit_value' => 'decimal:3',
    ];

    public function isTimeRental(): bool
    {
        return $this->booking_type === self::BOOKING_TYPE_TIME_RENTAL;
    }

    // Booking types General Settings has turned on, in display order.
    public static function enabledBookingTypes(): array
    {
        return array_values(array_filter([
            filter_var(BookingSetting::get('booking_type_tickets_enabled', true), FILTER_VALIDATE_BOOL) ? self::BOOKING_TYPE_TICKETS : null,
            filter_var(BookingSetting::get('booking_type_time_rental_enabled', false), FILTER_VALIDATE_BOOL) ? self::BOOKING_TYPE_TIME_RENTAL : null,
        ]));
    }

    // Defaults a new rental event starts from (General Settings → Booking types).
    public static function rentalDefaults(): array
    {
        $durations = BookingSetting::get('rental_default_durations');
        $durations = is_string($durations) ? json_decode($durations, true) : $durations;

        return [
            'rental_slot_minutes' => (int) BookingSetting::get('rental_default_slot_minutes', 60),
            'rental_durations' => array_map('intval', $durations ?: [60, 120]),
            'rental_payment_mode' => BookingSetting::get('rental_default_payment_mode', self::RENTAL_PAYMENT_DEPOSIT),
            'rental_deposit_type' => BookingSetting::get('rental_default_deposit_type', 'percent'),
            'rental_deposit_value' => (float) BookingSetting::get('rental_default_deposit_value', 30),
        ];
    }

    public static function rentalBookingHorizonDays(): int
    {
        return (int) BookingSetting::get('rental_booking_horizon_days', 30);
    }

    // Hours before a court booking that its reminder goes out; 0 = no reminders.
    public static function rentalReminderHours(): int
    {
        return (int) BookingSetting::get('rental_reminder_hours', 3);
    }

    // Whether a scan on the staff check-in page admits the ticket by itself.
    public function checksInAutomatically(): bool
    {
        return ($this->checkin_mode ?: BookingSetting::get('checkin_mode', 'manual')) === 'auto';
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'title', 'description', 'location', 'location_link', 'organizer', 'organizer_phone',
                'status', 'start_date', 'end_date', 'max_attendees', 'dates_only', 'daily_capacity', 'entries_per_ticket', 'reentry_wait_minutes', 'checkin_mode',
                'booking_cutoff_enabled', 'booking_cutoff_value', 'booking_cutoff_unit',
                'is_recurring', 'recurring_days', 'special_days', 'show_day_filter',
                'timeline', 'faq', 'terms_and_conditions', 'terms_url', 'admission_policies', 'promotional_video_url',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($event) {
            if (empty($event->slug)) {
                $event->slug = Str::slug($event->getTranslation('title', 'en'));
            }
        });

        static::saving(function ($event) {
            // Ticket types point at a custom day by its id, so renaming the day keeps its tickets.
            if ($event->isDirty('special_days') && $event->special_days) {
                $event->special_days = array_map(fn (array $day) => array_merge($day, [
                    'id' => ctype_alnum((string) ($day['id'] ?? '')) ? $day['id'] : Str::random(8),
                ]), array_values($event->special_days));
            }
        });

        static::saved(function ($event) {
            if ($event->dates_only && ($event->wasRecentlyCreated || $event->wasChanged([
                'dates_only', 'daily_capacity', 'start_date', 'end_date', 'is_recurring', 'recurring_days',
            ]))) {
                $event->syncAllDaySlots((int) $event->getRawOriginal('daily_capacity'));
            }

            if ($event->isTimeRental() && ($event->wasRecentlyCreated || $event->wasChanged([
                'booking_type', 'rental_slot_minutes', 'rental_opening_hours', 'start_date', 'end_date', 'is_recurring', 'recurring_days',
            ]))) {
                $event->syncRentalSlots();
            }
        });
    }

    // Relationships
    public function timeSlots()
    {
        return $this->hasMany(TimeSlot::class);
    }

    public function ticketTypes()
    {
        return $this->hasMany(TicketType::class);
    }

    public function extraServices()
    {
        return $this->hasMany(ExtraService::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function commissionSettings()
    {
        return $this->hasMany(CommissionSetting::class);
    }

    public function signageSetting()
    {
        return $this->hasOne(EventSignageSetting::class);
    }

    public function fieldVisibilitySetting()
    {
        return $this->hasOne(EventFieldVisibilitySetting::class);
    }

    public function kiosks()
    {
        return $this->hasMany(Kiosk::class);
    }

    public function reportSubscription()
    {
        return $this->hasOne(EventReportSubscription::class);
    }

    // Returns the configured signage settings for this event, or an
    // unsaved instance carrying the column defaults so the signage
    // dashboard always has values to render even before an admin
    // configures anything.
    public function signageSettingOrDefault(): EventSignageSetting
    {
        return $this->signageSetting ?? new EventSignageSetting([
            'early_arrival_minutes' => 5,
            'gathering_alert_minutes' => 5,
            'ready_threshold_minutes' => 15,
            'soon_threshold_minutes' => 60,
            'upcoming_trips_count' => 4,
            'language_switch_seconds' => 10,
            'is_enabled' => true,
        ]);
    }

    // Returns this event's [show_x => bool, require_x => bool] attendee-field
    // overrides for the given flow ("event_booking" or "kiosk"), or null when
    // no override is configured — the caller should fall back to the global
    // booking settings in that case.
    public function fieldVisibilityOverridesFor(string $scope): ?array
    {
        return $this->fieldVisibilitySetting?->overridesFor($scope);
    }

    // Scopes
    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    public function scopeUpcoming($query)
    {
        return $query->where('end_date', '>=', now()->format('Y-m-d'));
    }

    // Access control helpers
    public function isPrivate(): bool
    {
        return $this->status === 'private';
    }

    public function isGuestVisible(): bool
    {
        return in_array($this->status, ['published', 'private'], true);
    }

    public function checkPassword(?string $value): bool
    {
        return $this->isPrivate()
            && filled($this->password)
            && filled($value)
            && hash_equals($this->password, $value);
    }

    // Keeps one all-day slot per upcoming date of a "dates only" event. Days the
    // admin closed or gave their own capacity are left as they are.
    protected function syncAllDaySlots(int $previousCapacity): void
    {
        DB::transaction(function () use ($previousCapacity) {
            // Two simultaneous saves must not both create a date's slot (double capacity).
            static::whereKey($this->id)->lockForUpdate()->first();

            $dates = $this->getAvailableDates();
            $upcoming = fn () => $this->timeSlots()->where('is_all_day', true)->where('date', '>=', today()->format('Y-m-d'));

            $upcoming()->whereNotIn('date', $dates)->whereDoesntHave('bookings')->delete();
            $upcoming()->where('max_attendees', $previousCapacity)->update(['max_attendees' => $this->daily_capacity]);

            $existing = $upcoming()->get()->map(fn ($slot) => $slot->date->format('Y-m-d'))->all();

            foreach (array_diff($dates, $existing) as $date) {
                $this->timeSlots()->create([
                    'date' => $date,
                    'start_time' => '00:00',
                    // The odd second can't clash with a real 00:00-00:00 slot (unique index on date + times).
                    'end_time' => '00:00:01',
                    'max_attendees' => $this->daily_capacity,
                    'is_active' => true,
                    'is_all_day' => true,
                ]);
            }
        });
    }

    // Keeps one capacity-1 slot per rental_slot_minutes within opening hours, from today
    // to the booking horizon. Booked slots are never deleted, only deactivated.
    public function syncRentalSlots(): void
    {
        $length = (int) $this->rental_slot_minutes;
        if ($length <= 0) {
            return;
        }

        DB::transaction(function () use ($length) {
            static::whereKey($this->id)->lockForUpdate()->first();

            $horizon = today()->addDays(static::rentalBookingHorizonDays())->format('Y-m-d');
            $wanted = [];
            foreach ($this->getAvailableDates() as $date) {
                if ($date > $horizon) {
                    break;
                }
                foreach ($this->rentalSlotTimesFor(Carbon::parse($date), $length) as [$day, $start, $end]) {
                    // Two business days can't both sell the same hour: the first one keeps it.
                    $wanted["{$day} {$start}"] ??= [$date, $day, $start, $end];
                }
            }

            // By business date: last night's after-midnight hours (dated today) are still on sale.
            $existing = $this->timeSlots()->where('business_date', '>=', today()->format('Y-m-d'))
                ->withCount(['bookings', 'rentalBookings'])->get();

            $kept = [];
            foreach ($existing as $slot) {
                $held = $slot->bookings_count || $slot->rental_bookings_count;

                $key = $slot->date->format('Y-m-d').' '.substr($slot->getRawOriginal('start_time'), 0, 5).':00';
                $fits = isset($wanted[$key])
                    && substr($slot->getRawOriginal('end_time'), 0, 5).':00' === $wanted[$key][3]
                    && $slot->business_date?->format('Y-m-d') === $wanted[$key][0];

                if ($fits) {
                    unset($wanted[$key]);
                } elseif ($held) {
                    $slot->update(['is_active' => false]);
                } elseif ($slot->business_date->format('Y-m-d') <= $horizon || isset($wanted[$key])) {
                    // Past the horizon too when the new grid wants its hour: the unique index would refuse both.
                    $slot->delete();

                    continue;
                }
                $kept[] = [$slot->getStartDateTime(), $slot->getEndDateTime()];
            }

            foreach ($wanted as [$business, $day, $start, $end]) {
                $from = Carbon::parse("{$day} {$start}");
                $until = Carbon::parse("{$day} {$end}");
                if ($until->lte($from)) {
                    $until->addDay();
                }

                // A new grid (other slot length or hours) must not sell time a remaining slot covers.
                if (collect($kept)->contains(fn ($b) => $from->lt($b[1]) && $b[0]->lt($until))) {
                    continue;
                }

                TimeSlot::$gridSync = true;
                try {
                    $this->timeSlots()->make([
                        'date' => $day,
                        'business_date' => $business,
                        'start_time' => $start,
                        'end_time' => $end,
                        'max_attendees' => 1,
                        'is_active' => true,
                        'booking_channel' => 'both',
                    ])->setRelation('event', $this)->save();
                } finally {
                    TimeSlot::$gridSync = false;
                }
            }
        });
    }

    // [[date 'Y-m-d', start 'H:i:s', end 'H:i:s'], …] sold under business day $date. A close at or
    // before the open means the next day: those hours get the next calendar date.
    protected function rentalSlotTimesFor(Carbon $date, int $length): array
    {
        $hours = ($this->rental_opening_hours ?? [])[(string) $date->dayOfWeek] ?? null;
        if (empty($hours['open']) || empty($hours['close'])) {
            return [];
        }

        $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $toTime = fn (int $m) => sprintf('%02d:%02d:00', intdiv($m, 60), $m % 60);

        $open = $toMinutes($hours['open']);
        $close = $toMinutes($hours['close']);
        if ($close <= $open) {
            $close += 1440;
        }

        // An optional daily break (e.g. 13:00-14:00), on the same clock: before the open = after midnight.
        $breakFrom = $breakTo = null;
        if (filled($hours['break_from'] ?? null) && filled($hours['break_to'] ?? null)) {
            $breakFrom = $toMinutes($hours['break_from']) + ($toMinutes($hours['break_from']) < $open ? 1440 : 0);
            $breakTo = $toMinutes($hours['break_to']) + ($toMinutes($hours['break_to']) < $open ? 1440 : 0);
        }

        $times = [];
        for ($m = $open; $m + $length <= $close; $m += $length) {
            if ($breakFrom !== null && $m < $breakTo && $breakFrom < $m + $length) {
                $m = $breakTo - $length; // the grid restarts when the break ends

                continue;
            }
            $next = $m >= 1440;
            $end = $m + $length - ($next ? 1440 : 0);
            $times[] = [
                ($next ? $date->copy()->addDay() : $date)->format('Y-m-d'),
                $toTime($m % 1440),
                // A slot ending at midnight keeps '24:00'; one crossing it ends on the next day's clock.
                $toTime($end > 1440 ? $end - 1440 : $end),
            ];
        }

        return $times;
    }

    // Whether the slot is one the current opening hours would make (not left over from an older grid).
    public function isOnRentalGrid(TimeSlot $slot): bool
    {
        $length = (int) $this->rental_slot_minutes;
        if ($length <= 0) {
            return true;
        }
        $grid = $this->rentalSlotTimesFor($slot->business_date, $length);
        $hm = fn (string $t) => substr($t, 0, 5);

        return collect($grid)->contains(fn ($t) => $t[0] === $slot->date->format('Y-m-d')
            && $hm($t[1]) === $hm($slot->getRawOriginal('start_time'))
            && $hm($t[2]) === $hm($slot->getRawOriginal('end_time')));
    }

    public function rentalPriceRules()
    {
        return $this->hasMany(RentalPriceRule::class);
    }

    // What one rental slot costs: the hourly price on its business day (a weekday rule wins
    // over an every-day rule; no rule = the base price) for the slot's length.
    public function rentalSlotPrice(TimeSlot $slot): float
    {
        $day = $slot->business_date->dayOfWeek;
        $minutes = $slot->businessMinutes();

        $rule = $this->rentalPriceRules
            ->filter(fn (RentalPriceRule $r) => $r->covers($day, $minutes))
            ->sortBy(fn (RentalPriceRule $r) => $r->days_of_week === null ? 1 : 0)
            ->first();

        return round((float) ($rule?->price_per_hour ?? $this->rental_base_price_per_hour ?? 0) * (int) $this->rental_slot_minutes / 60, 3);
    }

    // The back-to-back slots covering $minutes from $start on its business day (midnight may fall
    // inside), or null when the run isn't an allowed duration or runs past closing.
    // Availability is the caller's check.
    public function rentalRunFrom(TimeSlot $start, int $minutes): ?Collection
    {
        $length = (int) $this->rental_slot_minutes;
        if ($length <= 0 || $start->event_id !== $this->id || ! in_array($minutes, array_map('intval', $this->rental_durations ?? []), true)) {
            return null;
        }

        $count = intdiv($minutes, $length);
        $day = $this->timeSlots()
            ->where('business_date', $start->business_date->format('Y-m-d'))
            ->orderBy('date')->orderBy('start_time')
            ->get();

        $from = $day->search(fn (TimeSlot $slot) => $slot->id === $start->id);
        $slots = $from === false ? collect() : $day->slice($from, $count)->values();

        return $slots->count() === $count && static::rentalSlotsAreBackToBack($slots) ? $slots : null;
    }

    // Each slot starts the moment the one before it ends (real date and time, across midnight too).
    public static function rentalSlotsAreBackToBack(Collection $slots): bool
    {
        foreach ($slots as $i => $slot) {
            $previous = $slots[$i - 1] ?? null;
            if ($previous && ! $previous->getEndDateTime()->eq($slot->getStartDateTime())) {
                return false;
            }
        }

        return true;
    }

    // What a customer pays online for a rental of $total: the deposit, never more than the total.
    public function rentalDepositFor(float $total): float
    {
        if ($this->rental_payment_mode !== self::RENTAL_PAYMENT_DEPOSIT) {
            return round($total, 3);
        }

        $value = (float) $this->rental_deposit_value;
        $deposit = $this->rental_deposit_type === 'fixed' ? $value : $total * $value / 100;

        // A 0 deposit can't be charged online; take the full amount instead of a dead checkout.
        return round($deposit > 0 ? min($deposit, $total) : $total, 3);
    }

    // The one hidden "rate" every rental booking's attendee is sold on (never listed: inactive).
    public function rentalTicketType(): TicketType
    {
        return $this->ticketTypes()->firstOrCreate(['is_system' => true], [
            'name' => ['en' => 'Field rental', 'ar' => 'تأجير الملعب'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 0,
            'quantity_available' => 1000000,
            'is_active' => false,
        ]);
    }

    // Switching between timed and dates-only would strand these customers' seats
    // on slots that no longer count towards what is being sold.
    public function hasUpcomingBookings(): bool
    {
        return $this->bookings()->holdingCapacity()->whereDate('event_date', '>=', today())->exists();
    }

    // What makes this date special (females only, kids day...), ready to show, or null for a normal day.
    // Which tickets it sells: sellsOn(). Who may be booked: admissionProblems().
    public function specialDay(string $date, ?string $locale = null): ?array
    {
        $day = $this->specialDayRow($date);

        return $day ? $this->describeSpecialDay($day, $locale ?? app()->getLocale()) : null;
    }

    private function specialDayRow(string $date): ?array
    {
        foreach ($this->special_days ?? [] as $day) {
            if (in_array($date, $day['dates'] ?? [], true)) {
                return $day;
            }
        }

        return null;
    }

    // `key` is what a ticket type's day_types holds: the type, or custom-{id} for a day the admin named.
    private function describeSpecialDay(array $day, string $locale): array
    {
        $type = isset(self::SPECIAL_DAY_TYPES[$day['type'] ?? '']) ? $day['type'] : 'custom';
        $custom = $type === 'custom';
        $rules = self::rulesOf($day);
        // The gender rule says exactly who may come, so it replaces the ready-made note.
        $note = ($day['note'][$locale] ?? null)
            ?: ($custom || isset($rules['gender']) ? null : __("event.special_days.notes.{$type}", [], $locale));

        return [
            'key' => $custom ? 'custom-'.($day['id'] ?? '') : $type,
            'label' => $custom ? ($day['name'][$locale] ?? $day['name']['en'] ?? '') : __("event.special_days.types.{$type}", [], $locale),
            'note' => trim($note.' '.implode(' ', self::describeRules($rules, $locale))) ?: null,
            'icon' => ($custom ? $day['icon'] ?? null : null) ?: self::SPECIAL_DAY_TYPES[$type]['icon'],
            'color' => ($custom ? $day['color'] ?? null : null) ?: self::SPECIAL_DAY_TYPES[$type]['color'],
        ];
    }

    /** @return array{gender?: string, gender_free_under?: int, min_age?: int, max_age?: int} only what the admin set */
    private static function rulesOf(array $day): array
    {
        $ages = array_map(intval(...), array_filter(Arr::only($day, ['gender_free_under', 'min_age', 'max_age']), filled(...)));

        return in_array($day['gender'] ?? null, ['female', 'male'], true)
            ? ['gender' => $day['gender']] + $ages
            : Arr::except($ages, 'gender_free_under');
    }

    /** @return array<string, string> keyed by rule */
    private static function describeRules(array $rules, string $locale): array
    {
        $lines = [];
        foreach ($rules as $rule => $value) {
            $lines[$rule] = match ($rule) {
                'gender' => __("event.admission.{$value}_only", [], $locale),
                'gender_free_under' => __("event.admission.{$rules['gender']}_free_under", ['age' => $value], $locale),
                default => __("event.admission.{$rule}", ['age' => $value], $locale),
            };
        }

        return $lines;
    }

    /** Who may be booked on this date; empty when everyone may. See rulesOf(). */
    public function admissionRules(string $date): array
    {
        return self::rulesOf($this->specialDayRow($date) ?? []);
    }

    /**
     * Why this person can't be booked on this date, by the field to correct; ages are on that date.
     *
     * @param  array{gender?: ?string, date_of_birth?: mixed}  $person
     * @param  bool  $strict  a missing detail is a problem too; staff see the person, so for them it is not
     * @return array{gender?: string, date_of_birth?: string}
     */
    public function admissionProblems(string $date, array $person, bool $strict = false): array
    {
        if (! $rules = $this->admissionRules($date)) {
            return [];
        }

        $text = self::describeRules($rules, app()->getLocale());
        $gender = ($person['gender'] ?? null) ?: null;
        $born = filled($person['date_of_birth'] ?? null) ? rescue(fn () => Carbon::parse($person['date_of_birth']), report: false) : null;
        $age = $born && $born->lte(Carbon::parse($date)) ? (int) $born->diffInYears(Carbon::parse($date)) : null;
        $problems = [];

        if (isset($rules['gender']) && $gender !== $rules['gender'] && ($gender || $strict)
            && ! ($gender && $age !== null && $age < ($rules['gender_free_under'] ?? 0))) {
            $problems['gender'] = trim($text['gender'].' '.($text['gender_free_under'] ?? ''));
        }

        $outside = $age === null ? $strict : $age < ($rules['min_age'] ?? 0) || $age > ($rules['max_age'] ?? PHP_INT_MAX);
        if ($outside && $ageText = array_intersect_key($text, ['min_age' => 1, 'max_age' => 1])) {
            $problems['date_of_birth'] = implode(' ', $ageText);
        }

        return $problems;
    }

    /** @return array<string, string> the kinds of day this event has, to choose which ones a ticket or service is sold for */
    public function dayTypeOptions(): array
    {
        return [self::NORMAL_DAY => __('event.special_days.normal')] + collect($this->special_days)
            ->map(fn (array $day) => $this->describeSpecialDay($day, app()->getLocale()))
            ->pluck('label', 'key')->all();
    }

    /** @return array<string, string> the kinds of day any event can have, for a promo code that is not tied to one */
    public static function commonDayTypeOptions(): array
    {
        return [self::NORMAL_DAY => __('event.special_days.normal')]
            + Arr::except(__('event.special_days.types'), 'custom');
    }

    // A ticket type, service or promo code with no day_types is for every day.
    public function sellsOn(TicketType|ExtraService|PromoCode $item, string $date): bool
    {
        return ! $item->day_types
            || in_array($this->specialDay($date)['key'] ?? self::NORMAL_DAY, $item->day_types, true);
    }

    /** @return list<string> kinds of upcoming day customers can pick but that have no ticket on sale */
    public function dayTypesWithoutTickets(): array
    {
        $types = $this->ticketTypes()->where('is_system', false)->where('is_active', true)->get();

        // An event still being set up has no tickets at all; that needs no warning.
        return $types->isEmpty() || $this->isTimeRental() ? [] : collect($this->getAvailableDates())
            ->reject(fn (string $date) => $types->contains(fn (TicketType $type) => $this->sellsOn($type, $date)))
            ->map(fn (string $date) => $this->specialDay($date)['label'] ?? __('event.special_days.normal'))
            ->unique()->values()->all();
    }

    // Helper methods
    public function getAvailableDates()
    {
        $dates = [];
        $today = now()->startOfDay();
        $current = $this->start_date->copy();

        if ($current->lt($today)) {
            $current = $today->copy();
        }

        while ($current->lte($this->end_date)) {
            if ($this->is_recurring) {
                $dayName = strtolower($current->format('l'));
                if (in_array($dayName, $this->recurring_days ?? [])) {
                    $dates[] = $current->format('Y-m-d');
                }
            } else {
                $dates[] = $current->format('Y-m-d');
            }
            $current->addDay();
        }

        return $dates;
    }

    // Dates within getAvailableDates() that also have at least one active,
    // generated TimeSlot whose start datetime hasn't already passed and
    // whose booking cutoff (if configured) hasn't been reached yet.
    public function getBookableDates()
    {
        $now = now();

        $slotDates = $this->timeSlots()
            ->sellable()
            ->get()
            ->filter(function ($slot) use ($now) {
                return $slot->getSalesEndDateTime()->gt($now) && ! $this->isBookingCutoffPassed($slot);
            })
            ->map(fn ($slot) => $slot->business_date->format('Y-m-d'))
            ->unique();

        $dates = $this->getAvailableDates();
        // Last night's after-midnight court hours are still sold under yesterday until they start.
        $yesterday = today()->subDay()->format('Y-m-d');
        if ($this->isTimeRental() && $this->start_date && $this->start_date->format('Y-m-d') <= $yesterday) {
            array_unshift($dates, $yesterday);
        }

        return array_values(array_intersect($dates, $slotDates->all()));
    }

    // Whether the public booking page has a time with places to sell right now.
    // Read in small batches: the first times nearly always answer it.
    public function sellsOnline(): bool
    {
        $dates = $this->getAvailableDates();

        return $this->status === 'published' && $this->timeSlots()
            ->sellable()
            ->whereIn('booking_channel', ['both', 'online'])
            ->where('date', '>=', today()->subDay()->format('Y-m-d'))
            ->withSum(['bookings as held_quantity' => fn ($query) => $query->holdingCapacity()], 'quantity')
            ->orderBy('date')->orderBy('start_time')->orderBy('id')
            ->lazy(50)
            ->contains(fn (TimeSlot $slot) => $slot->max_attendees > (int) $slot->held_quantity
                && $slot->getSalesEndDateTime()->isFuture()
                && ! $this->isBookingCutoffPassed($slot)
                && in_array($slot->business_date->format('Y-m-d'), $dates, true));
    }

    // Dates whose active, still-bookable (future, cutoff not reached) time
    // slots exist but are all fully booked (zero remaining capacity) — the
    // date still shows on the calendar, but there is nothing left to sell for it.
    public function getSoldOutDates(): array
    {
        $now = now();

        $slots = $this->timeSlots()
            ->sellable()
            ->get()
            ->filter(function ($slot) use ($now) {
                return $slot->getSalesEndDateTime()->gt($now) && ! $this->isBookingCutoffPassed($slot);
            });

        if ($slots->isEmpty()) {
            return [];
        }

        // getRemainingCapacity() would run one booked-quantity query per slot
        // here (this method checks every future slot on every calendar
        // render) — batch it into a single grouped sum instead.
        // Rental bookings hold every slot through booking_time_slots, not time_slot_id.
        $bookedBySlot = $this->isTimeRental()
            ? DB::table('booking_time_slots')
                ->join('bookings', 'bookings.id', '=', 'booking_time_slots.booking_id')
                ->whereIn('booking_time_slots.time_slot_id', $slots->pluck('id'))
                ->whereIn('bookings.id', Booking::holdingCapacity()->select('id'))
                ->groupBy('booking_time_slots.time_slot_id')
                ->selectRaw('booking_time_slots.time_slot_id, sum(bookings.quantity) as total_qty')
                ->pluck('total_qty', 'time_slot_id')
            : Booking::whereIn('time_slot_id', $slots->pluck('id'))
                ->holdingCapacity()
                ->groupBy('time_slot_id')
                ->selectRaw('time_slot_id, sum(quantity) as total_qty')
                ->pluck('total_qty', 'time_slot_id');

        return $slots
            ->groupBy(fn ($slot) => $slot->business_date->format('Y-m-d'))
            ->filter(fn ($slotsForDate) => $slotsForDate->every(
                fn ($slot) => max(0, $slot->max_attendees - (int) ($bookedBySlot[$slot->id] ?? 0)) < 1
            ))
            ->keys()
            ->all();
    }

    // Total minutes before a time slot's start that bookings close for this
    // event, or null when no cutoff is configured (bookings stay open until
    // the slot itself starts).
    public function getBookingCutoffMinutes(): ?int
    {
        return self::cutoffMinutesFor($this->booking_cutoff_enabled, $this->booking_cutoff_value, $this->booking_cutoff_unit);
    }

    // The moment bookings close for the given slot, or null when no cutoff
    // is configured for this event.
    public function bookingClosesAt(TimeSlot $slot): ?Carbon
    {
        return self::cutoffClosesAtFor($slot, $this->getBookingCutoffMinutes());
    }

    // Shared cutoff math, extracted so a Kiosk-level cutoff override (see
    // Kiosk::bookingCutoffOverride()) can compute against its own
    // enabled/value/unit trio without duplicating this logic.
    public static function cutoffMinutesFor(?bool $enabled, ?int $value, ?string $unit): ?int
    {
        if (! $enabled || ! $value) {
            return null;
        }

        return $unit === 'hours' ? $value * 60 : $value;
    }

    public static function cutoffClosesAtFor(TimeSlot $slot, ?int $cutoffMinutes): ?Carbon
    {
        if ($cutoffMinutes === null) {
            return null;
        }

        return $slot->getSalesEndDateTime()->subMinutes($cutoffMinutes);
    }

    public function isBookingCutoffPassed(TimeSlot $slot): bool
    {
        $closesAt = $this->bookingClosesAt($slot);

        return $closesAt !== null && now()->gte($closesAt);
    }

    public function getTotalBookings()
    {
        return $this->bookings()->whereNotIn('status', ['cancelled', 'refunded'])->sum('quantity');
    }

    public function getRemainingCapacity()
    {
        return max(0, $this->max_attendees - $this->getTotalBookings());
    }

    // Extracts the video ID from a youtube.com/youtu.be URL so the booking
    // page can embed it, or null if the URL doesn't look like YouTube.
    public function getPromotionalVideoEmbedId(): ?string
    {
        if (blank($this->promotional_video_url)) {
            return null;
        }

        if (preg_match('/(?:youtu\.be\/|youtube\.com\/(?:watch\?v=|embed\/|shorts\/))([a-zA-Z0-9_-]{11})/', $this->promotional_video_url, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
