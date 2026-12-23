<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// An hourly price for a time window of a rental event; days_of_week null = every day.
class RentalPriceRule extends Model
{
    protected $fillable = ['event_id', 'days_of_week', 'start_time', 'end_time', 'price_per_hour'];

    protected $casts = [
        'days_of_week' => 'array',
        'price_per_hour' => 'decimal:3',
    ];

    // No days ticked in the form = every day.
    public function setDaysOfWeekAttribute($value): void
    {
        $days = array_values(array_map('intval', (array) $value));
        $this->attributes['days_of_week'] = $days === [] ? null : json_encode($days);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    // Whether a slot starting at $startTime ('H:i[:s]') on $dayOfWeek is priced by this rule.
    public function covers(int $dayOfWeek, string $startTime): bool
    {
        $hm = fn (string $t) => substr($t, 0, 5);

        return ($this->days_of_week === null || in_array($dayOfWeek, array_map('intval', $this->days_of_week), true))
            && $hm($this->start_time) <= $hm($startTime)
            && $hm($startTime) < $hm($this->end_time);
    }
}
