<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('booking_type', 20)->default('tickets')->index()->after('status');
            $table->unsignedSmallInteger('rental_slot_minutes')->nullable();
            $table->json('rental_durations')->nullable();
            $table->json('rental_opening_hours')->nullable();
            $table->decimal('rental_base_price_per_hour', 10, 3)->nullable();
            $table->string('rental_payment_mode', 10)->nullable();
            $table->string('rental_deposit_type', 10)->nullable();
            $table->decimal('rental_deposit_value', 10, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['booking_type']);
            $table->dropColumn([
                'booking_type', 'rental_slot_minutes', 'rental_durations', 'rental_opening_hours',
                'rental_base_price_per_hour', 'rental_payment_mode', 'rental_deposit_type', 'rental_deposit_value',
            ]);
        });
    }
};
