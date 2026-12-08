<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LuckyDrawWinner extends Model
{
    protected $fillable = ['booking_attendee_id', 'prize', 'removed_at'];

    protected $casts = ['removed_at' => 'datetime'];

    public function draw(): BelongsTo
    {
        return $this->belongsTo(LuckyDraw::class, 'lucky_draw_id');
    }

    public function attendee(): BelongsTo
    {
        return $this->belongsTo(BookingAttendee::class, 'booking_attendee_id');
    }
}
