<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// One admission to a controlled extra service (e.g. a circus). Written only by ExtraService::admit().
class ServiceEntry extends Model
{
    public $timestamps = false;

    protected $fillable = ['extra_service_id', 'booking_attendee_id', 'entered_at'];

    protected $casts = ['entered_at' => 'datetime'];

    public function attendee()
    {
        return $this->belongsTo(BookingAttendee::class, 'booking_attendee_id');
    }
}
