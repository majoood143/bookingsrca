<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// One admission of one ticket, by a gate or by staff. Written only by BookingAttendee.
class TicketEntry extends Model
{
    public $timestamps = false;

    protected $fillable = ['booking_attendee_id', 'entered_at'];

    protected $casts = ['entered_at' => 'datetime'];
}
