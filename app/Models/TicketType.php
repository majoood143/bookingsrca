<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Translatable\HasTranslations;

class TicketType extends Model
{
    use HasFactory, HasTranslations, LogsActivity;

    protected $fillable = [
        'event_id',
        'name',
        'description',
        'admission_policies',
        'price',
        'quantity_available',
        'quantity_sold',
        'sale_start_date',
        'sale_end_date',
        'day_types',
        'dependency_optional_by_day',
        'is_active',
        'is_system',
    ];

    protected $translatable = ['name', 'description', 'admission_policies'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['event_id', 'name', 'admission_policies', 'price', 'quantity_available', 'sale_start_date', 'sale_end_date', 'day_types', 'dependency_optional_by_day', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $casts = [
        'price' => 'decimal:3',
        'sale_start_date' => 'date',
        'sale_end_date' => 'date',
        'day_types' => 'array',
        'dependency_optional_by_day' => 'boolean',
        'is_active' => 'boolean',
        'is_system' => 'boolean',
    ];

    // Relationships
    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    // A mixed booking stores only its first type on bookings; the others live on attendee rows.
    public function isInUse(): bool
    {
        return $this->bookings()->exists() || BookingAttendee::where('ticket_type_id', $this->id)->exists();
    }

    public function dependsOnMany()
    {
        return $this->belongsToMany(
            TicketType::class,
            'ticket_type_dependencies',
            'ticket_type_id',
            'depends_on_ticket_type_id'
        );
    }

    public function dependents()
    {
        return $this->belongsToMany(
            TicketType::class,
            'ticket_type_dependencies',
            'depends_on_ticket_type_id',
            'ticket_type_id'
        );
    }

    // Helper methods

    // Mirrors TimeSlot::getActiveBookedQuantity(): Booking::holdingCapacity(), computed live. Counted per
    // attendee: a mixed booking (1 adult + 3 child) stores only its first type
    // on bookings.ticket_type_id, so summing bookings.quantity would charge all
    // four tickets to that one type.
    public function getActiveSoldQuantity(): int
    {
        return BookingAttendee::where('booking_attendees.ticket_type_id', $this->id)
            ->whereIn('booking_id', Booking::holdingCapacity()->select('id'))
            ->count();
    }

    public function getRemainingQuantity()
    {
        return max(0, $this->quantity_available - $this->getActiveSoldQuantity());
    }

    public function isAvailable($quantity = 1)
    {
        if (! $this->is_active) {
            return false;
        }

        $now = now()->format('Y-m-d');

        if ($this->sale_start_date && $now < $this->sale_start_date->format('Y-m-d')) {
            return false;
        }

        if ($this->sale_end_date && $now > $this->sale_end_date->format('Y-m-d')) {
            return false;
        }

        return $quantity <= 0 || $this->getRemainingQuantity() >= $quantity;
    }
}
