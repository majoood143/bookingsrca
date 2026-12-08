<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('booking_settings')->insertOrIgnore([
            'key' => 'show_free_label',
            'value' => 'true',
            'type' => 'boolean',
            'description' => 'Show "FREE" instead of 0.000 for zero-priced tickets in the booking flow and emails',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('booking_settings')->where('key', 'show_free_label')->delete();
    }
};
