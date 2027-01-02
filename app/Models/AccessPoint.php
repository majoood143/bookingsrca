<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Translatable\HasTranslations;

// A gate or desk where staff sell tickets to walk-in customers.
class AccessPoint extends Model
{
    use HasTranslations, LogsActivity;

    protected $fillable = ['name', 'is_active', 'event_id', 'has_printer', 'browser_print', 'print_by_default', 'check_in_by_default', 'ticket_copies', 'print_receipt', 'print_token'];

    protected $translatable = ['name'];

    protected $attributes = [
        'is_active' => true,
        'has_printer' => false,
        'browser_print' => false,
        'print_by_default' => true,
        'check_in_by_default' => true,
        'ticket_copies' => 1,
        'print_receipt' => false,
    ];

    protected $hidden = ['print_token'];

    protected $casts = [
        'is_active' => 'boolean',
        'has_printer' => 'boolean',
        'browser_print' => 'boolean',
        'print_by_default' => 'boolean',
        'check_in_by_default' => 'boolean',
        'ticket_copies' => 'integer',
        'print_receipt' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (AccessPoint $point) {
            if ($point->has_printer && blank($point->print_token)) {
                $point->print_token = Str::random(40);
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'is_active', 'event_id', 'has_printer', 'browser_print', 'print_by_default', 'check_in_by_default', 'ticket_copies', 'print_receipt'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
