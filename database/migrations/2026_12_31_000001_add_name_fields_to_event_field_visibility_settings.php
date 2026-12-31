<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'event_booking_show_first_name', 'event_booking_require_first_name',
        'event_booking_show_last_name', 'event_booking_require_last_name',
        'kiosk_show_first_name', 'kiosk_require_first_name',
        'kiosk_show_last_name', 'kiosk_require_last_name',
    ];

    public function up(): void
    {
        Schema::table('event_field_visibility_settings', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->boolean($column)->default(true);
            }
        });

        // Typed boolean: General Settings saves "false", which is only read as off with this type.
        foreach (['show_first_name' => 'first name', 'show_last_name' => 'last name'] as $key => $label) {
            DB::table('booking_settings')->insertOrIgnore([
                'key' => $key,
                'value' => 'true',
                'type' => 'boolean',
                'description' => "Show {$label} field in booking form",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('booking_settings')->whereIn('key', ['show_first_name', 'show_last_name'])->delete();
        Schema::table('event_field_visibility_settings', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
    }
};
