<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Translatable\HasTranslations;

class ExtraService extends Model
{
    use HasFactory, HasTranslations, LogsActivity;

    protected $fillable = [
        'event_id',
        'name',
        'description',
        'price',
        'quantity_available',
        'quantity_used',
        'day_types',
        'is_active',
        'requires_checkin',
    ];

    protected $translatable = ['name', 'description'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['event_id', 'name', 'description', 'price', 'quantity_available', 'day_types', 'is_active', 'requires_checkin'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $casts = [
        'price' => 'decimal:3',
        'day_types' => 'array',
        'is_active' => 'boolean',
        'requires_checkin' => 'boolean',
    ];

    // Relationships
    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function bookings()
    {
        return $this->belongsToMany(Booking::class, 'booking_extra_services')
            ->withPivot('quantity', 'price')
            ->withTimestamps();
    }

    public function entries()
    {
        return $this->hasMany(ServiceEntry::class);
    }

    // Helper methods

    // With the booking itself, or later with its ticket.
    public function boughtBy(Booking $booking): int
    {
        return (int) $this->bookings()
            ->where(fn ($query) => $query->where('bookings.id', $booking->id)
                ->orWhere(fn ($query) => $query->where('bookings.parent_booking_id', $booking->id)
                    ->whereIn('bookings.status', [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN])))
            ->sum('booking_extra_services.quantity');
    }

    // How many more this booking may buy: at most one per ticket, as on the website.
    public function allowanceFor(Booking $booking): int
    {
        return max(0, $booking->quantity - $this->boughtBy($booking));
    }

    public function usedBy(Booking $booking): int
    {
        return $this->entries()->whereHas('attendee', fn ($query) => $query->where('booking_id', $booking->id))->count();
    }

    // Lets one person in with any ticket of a booking that still has unused units, and returns the
    // entry, or why not. The booking lock stops two scanners using the same last unit.
    public function admit(BookingAttendee $attendee): ServiceEntry|string
    {
        return DB::transaction(function () use ($attendee) {
            $booking = Booking::lockForUpdate()->findOrFail($attendee->booking_id);

            return $this->refusalFor($booking)
                ?? $this->entries()->create(['booking_attendee_id' => $attendee->id, 'entered_at' => now()]);
        });
    }

    // Why this booking may not enter now, or null when it may.
    public function refusalFor(Booking $booking): ?string
    {
        return match (true) {
            $booking->event_id !== $this->event_id => 'not_found',
            ! in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN], true) => 'not_confirmed',
            ! $booking->isValidNow() => 'wrong_date',
            ($bought = $this->boughtBy($booking)) === 0 => 'not_bought',
            $this->usedBy($booking) >= $bought => 'all_used',
            default => null,
        };
    }

    /**
     * Sold units, entries and the busiest hour per service, for tickets dated in the range.
     *
     * @return array<int, array{sold: int, entered: int, unused: int, peak_hour: string|null}> keyed by service id
     */
    public static function checkInFigures(?string $from = null, ?string $until = null): array
    {
        $bookings = Booking::query()
            ->whereIn('bookings.status', [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN])
            ->when($from, fn ($query, $date) => $query->whereDate('bookings.event_date', '>=', $date))
            ->when($until, fn ($query, $date) => $query->whereDate('bookings.event_date', '<=', $date));

        $sold = (clone $bookings)
            ->join('booking_extra_services', 'booking_extra_services.booking_id', '=', 'bookings.id')
            ->groupBy('extra_service_id')
            ->selectRaw('extra_service_id, sum(booking_extra_services.quantity) as units')
            ->toBase()->pluck('units', 'extra_service_id');

        // shortcut: loads every entry time into memory, move the counts into SQL if one filter covers 100k+ entries.
        $entries = ServiceEntry::whereHas('attendee', fn ($query) => $query->whereIn('booking_id', $bookings->select('bookings.id')))
            ->get(['extra_service_id', 'entered_at'])
            ->groupBy('extra_service_id');

        return $sold->keys()->merge($entries->keys())->unique()->mapWithKeys(function ($id) use ($sold, $entries) {
            $times = $entries->get($id, collect());
            $peak = $times->countBy(fn ($entry) => $entry->entered_at->format('H'))->sortDesc()->keys()->first();

            return [$id => [
                'sold' => (int) ($sold[$id] ?? 0),
                'entered' => $times->count(),
                'unused' => max(0, (int) ($sold[$id] ?? 0) - $times->count()),
                'peak_hour' => $peak === null ? null : $peak.':00',
            ]];
        })->all();
    }

    // Mirrors TimeSlot::getActiveBookedQuantity(): Booking::holdingCapacity(), computed live.
    public function getActiveUsedQuantity(): int
    {
        return (int) $this->bookings()
            ->holdingCapacity()
            ->sum('booking_extra_services.quantity');
    }

    public function getRemainingQuantity()
    {
        if ($this->quantity_available === null) {
            return PHP_INT_MAX; // Unlimited
        }

        return max(0, $this->quantity_available - $this->getActiveUsedQuantity());
    }

    public function isAvailable($quantity = 1)
    {
        return $this->is_active && ($quantity <= 0 || $this->getRemainingQuantity() >= $quantity);
    }
}
