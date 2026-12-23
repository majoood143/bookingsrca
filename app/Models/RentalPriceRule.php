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

    // Whether a slot starting $minutes into the business day $dayOfWeek is priced by this rule.
    // An end at or before the start runs past midnight; an after-midnight slot (minutes from
    // 1440) also matches a rule written on the clock, e.g. 00:00-02:00.
    public function covers(int $dayOfWeek, int $minutes): bool
    {
        $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $start = $toMinutes($this->start_time);
        $end = $toMinutes($this->end_time);
        if ($end <= $start) {
            $end += 1440;
        }
        $within = fn (int $m) => $start <= $m && $m < $end;

        return ($this->days_of_week === null || in_array($dayOfWeek, array_map('intval', $this->days_of_week), true))
            && ($within($minutes) || ($minutes >= 1440 && $within($minutes - 1440)));
    }
}
