<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Court slots made by hand before TimeSlot enforced it could take more than one booking per hour.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('time_slots')
            ->whereIn('event_id', DB::table('events')->where('booking_type', 'time_rental')->select('id'))
            ->where('max_attendees', '!=', 1)
            ->update(['max_attendees' => 1]);
    }

    public function down(): void
    {
        // The old capacities aren't kept; nothing to restore.
    }
};
