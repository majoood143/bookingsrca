<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Translatable\HasTranslations;

class TimeSlot extends Model
{
    use HasFactory, HasTranslations, LogsActivity;

    protected $translatable = ['label'];

    protected $fillable = [
        'event_id',
        'date',
        'business_date',
        'start_time',
        'end_time',
        'label',
        'show_label_online',
        'show_label_kiosk',
        'show_capacity_online',
        'max_attendees',
        'current_bookings',
        'is_active',
        'booking_channel',
        'is_all_day',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['event_id', 'date', 'start_time', 'end_time', 'max_attendees', 'is_active', 'booking_channel'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $casts = [
        'date' => 'date',
        'business_date' => 'date',
        'start_time' => 'datetime:H:i',
        'end_time' => 'datetime:H:i',
        'is_active' => 'boolean',
        'show_label_online' => 'boolean',
        'show_label_kiosk' => 'boolean',
        'show_capacity_online' => 'boolean',
        'is_all_day' => 'boolean',
    ];

    // MySQL's native DATE column silently truncates a full "Y-m-d H:i:s"
    // string on write, but SQLite has no real date type and stores it
    // verbatim — which then breaks equality lookups like
    // where('date', '2026-08-29') against a stored '2026-08-29 00:00:00'.
    // Normalize here so storage is identical across both drivers.
    public function setDateAttribute($value): void
    {
        $this->attributes['date'] = $value ? Carbon::parse($value)->format('Y-m-d') : $value;
    }

    public function setBusinessDateAttribute($value): void
    {
        $this->attributes['business_date'] = $value ? Carbon::parse($value)->format('Y-m-d') : $value;
    }

    // Set by Event::syncRentalSlots(), which already never creates overlapping court slots.
    public static bool $gridSync = false;

    protected static function booted(): void
    {
        // Every slot not sold under the evening before is sold under its own date.
        static::saving(function (TimeSlot $slot) {
            if ($slot->business_date === null || ($slot->isDirty('date') && ! $slot->isDirty('business_date'))) {
                $slot->business_date = $slot->date;
            }

            // A court hour is one booking, however the slot was made (admin page, copy, API).
            if ((int) $slot->max_attendees !== 1 && $slot->event?->isTimeRental()) {
                $slot->max_attendees = 1;
            }

            // Two court slots covering the same minute would sell that time twice.
            if (! static::$gridSync && $slot->isDirty(['date', 'start_time', 'end_time']) && $slot->event?->isTimeRental() && $slot->overlapsAnotherSlot()) {
                throw ValidationException::withMessages(['data.start_time' => __('time_slot.validation.court_overlap')]);
            }
        });
    }

    // Whether another slot of the same event covers any of this slot's real time.
    public function overlapsAnotherSlot(): bool
    {
        $from = $this->getStartDateTime();
        $until = $this->getEndDateTime();

        return static::where('event_id', $this->event_id)
            ->when($this->exists, fn ($q) => $q->whereKeyNot($this->id))
            ->whereBetween('date', [$this->date->copy()->subDay()->format('Y-m-d'), $this->date->copy()->addDay()->format('Y-m-d')])
            ->get()
            ->contains(fn (TimeSlot $other) => $from->lt($other->getEndDateTime()) && $other->getStartDateTime()->lt($until));
    }

    // Events the Time Slots page may add slots to: not dates-only events (their day slot is
    // automatic) nor courts (hours come from opening hours), except the slot's own event.
    public static function offerableEvents(?TimeSlot $record): Builder
    {
        return Event::query()->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('dates_only', false)->where('booking_type', '!=', Event::BOOKING_TYPE_TIME_RENTAL))
            ->orWhere('id', $record?->event_id));
    }

    // A court's hour past midnight, sold under the evening before.
    public function isAfterMidnight(): bool
    {
        return $this->business_date !== null && ! $this->business_date->isSameDay($this->date);
    }

    // Start as minutes from the start of the business day (after midnight = 24:00 and up).
    public function businessMinutes(): int
    {
        $raw = $this->getRawOriginal('start_time') ?? $this->attributes['start_time'];

        return (int) substr($raw, 0, 2) * 60 + (int) substr($raw, 3, 2) + ($this->isAfterMidnight() ? 1440 : 0);
    }

    // Relationships
    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    // Time-rental bookings holding this slot (each also lists its first slot here).
    public function rentalBookings()
    {
        return $this->belongsToMany(Booking::class, 'booking_time_slots')->withPivot('price')->withTimestamps();
    }

    // Active slots of the kind the event currently sells: its all-day slots when
    // it is "dates only", its timed ones otherwise. The other kind is kept but dormant.
    public function scopeSellable($query)
    {
        return $query->where('time_slots.is_active', true)
            ->whereHas('event', fn ($event) => $event->whereColumn('events.dates_only', 'time_slots.is_all_day'));
    }

    // Helper methods

    public function matchesEventMode(): bool
    {
        return (bool) $this->is_all_day === (bool) $this->event->dates_only;
    }

    // When selling stops (before any cutoff): a timed slot at its start, an all-day one at midnight.
    public function getSalesEndDateTime(): Carbon
    {
        return $this->is_all_day ? $this->date->copy()->addDay()->startOfDay() : $this->getStartDateTime();
    }

    // Quantity currently held against this slot: confirmed bookings plus pending
    // ones still awaiting payment. Computed live (not from the current_bookings
    // counter, which only updates on confirm()) so in-flight checkouts count too.
    public function getActiveBookedQuantity(): int
    {
        // Rental bookings list every slot they hold (the first one too) in booking_time_slots.
        if ($this->event?->isTimeRental()) {
            return (int) $this->rentalBookings()->holdingCapacity()->sum('bookings.quantity');
        }

        return (int) $this->bookings()->holdingCapacity()->sum('quantity');
    }

    public function getRemainingCapacity()
    {
        return max(0, $this->max_attendees - $this->getActiveBookedQuantity());
    }

    public function isAvailable($quantity = 1)
    {
        return $this->is_active && $this->matchesEventMode() && $this->getRemainingCapacity() >= $quantity;
    }

    public function isBookableOnline(): bool
    {
        return in_array($this->booking_channel, ['both', 'online']);
    }

    public function isBookableAtKiosk(): bool
    {
        return in_array($this->booking_channel, ['both', 'kiosk']);
    }

    // Whether the custom `label` (e.g. "Bus 2") should be shown to customers
    // on the given booking flow. Only meaningful when a label was actually
    // set — the auto-numbered fallback is admin-facing only.
    public function showsLabelOnline(): bool
    {
        return filled($this->label) && $this->show_label_online;
    }

    public function showsLabelAtKiosk(): bool
    {
        return filled($this->label) && $this->show_label_kiosk;
    }

    // Whether the remaining-spots count, fill bar, and availability badge
    // should be shown to customers on the public online booking page. Slots
    // configured for a single booking (e.g. capacity 1) often want this
    // hidden since exposing the exact count is just noise.
    public function showsCapacityOnline(): bool
    {
        return $this->show_capacity_online;
    }

    // A slot is overnight when its end time is not strictly after its start
    // time (e.g. 23:30 - 00:30). Both columns are plain TIME values with no
    // date component, so this is purely a time-of-day comparison.
    public function isOvernight(): bool
    {
        return $this->end_time->format('H:i') <= $this->start_time->format('H:i');
    }

    // Real start instant, combining the slot's calendar `date` with its
    // time-of-day. Use this (not the bare `start_time` cast) for any
    // date-aware comparison, since `start_time` alone is always anchored to
    // "today" by the `datetime:H:i` cast.
    public function getStartDateTime(): Carbon
    {
        return Carbon::parse($this->date->format('Y-m-d').' '.$this->start_time->format('H:i:s'));
    }

    // Real end instant, rolled to the next calendar day when the slot is
    // overnight. This is the correct way to compute duration or to check
    // whether "now" still falls within the slot.
    public function getEndDateTime(): Carbon
    {
        $end = Carbon::parse($this->date->format('Y-m-d').' '.$this->end_time->format('H:i:s'));

        return $this->isOvernight() ? $end->addDay() : $end;
    }

    // End time formatted for display, with a "(next day)" indicator appended
    // when the slot rolls over midnight (e.g. "00:30 (next day)").
    public function getEndTimeLabel(): string
    {
        if ($this->is_all_day) {
            return __('time_slot.all_day');
        }

        $label = BookingSetting::formatTime($this->end_time);

        return $this->isOvernight() ? $label.' '.__('time_slot.suffix.next_day') : $label;
    }

    public function getStartTimeLabel(): string
    {
        return $this->is_all_day ? __('time_slot.all_day') : BookingSetting::formatTime($this->start_time);
    }

    public function getTimeRange(?string $locale = null)
    {
        if ($this->is_all_day) {
            return __('time_slot.all_day', [], $locale);
        }

        return BookingSetting::formatTime($this->start_time).' - '.$this->getEndTimeLabel();
    }

    // Admin-facing label for this slot (e.g. "Bus 2"), falling back to an
    // auto-numbered "Slot N" using the given position when none was set.
    // The custom label is translated per locale (falling back to the
    // default locale when only one language was filled in); only when
    // neither language has a label does the auto-numbered fallback kick in.
    public function displayLabel(int $ordinal, ?string $locale = null): string
    {
        $label = $this->getTranslation('label', $locale ?? app()->getLocale());

        return filled($label) ? $label : __('signage.slot_fallback_label', ['number' => $ordinal], $locale);
    }
}
