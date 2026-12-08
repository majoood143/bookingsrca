<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_field_visibility_settings', function (Blueprint $table) {
            // null = never configured (email + phone); [] = copying turned off.
            $table->json('event_booking_copy_fields')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('event_field_visibility_settings', function (Blueprint $table) {
            $table->dropColumn('event_booking_copy_fields');
        });
    }
};
