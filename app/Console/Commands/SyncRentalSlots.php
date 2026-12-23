<?php

namespace App\Console\Commands;

use App\Models\Event;
use Illuminate\Console\Command;

// Rolls each time-rental event's bookable window forward by one day.
class SyncRentalSlots extends Command
{
    protected $signature = 'rentals:sync-slots';

    protected $description = 'Generate upcoming hourly slots for time-rental events';

    public function handle(): int
    {
        Event::where('booking_type', Event::BOOKING_TYPE_TIME_RENTAL)
            ->whereIn('status', ['published', 'private'])
            ->whereDate('end_date', '>=', today())
            ->each(fn (Event $event) => $event->syncRentalSlots());

        return self::SUCCESS;
    }
}
