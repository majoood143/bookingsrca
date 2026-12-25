<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_points', function (Blueprint $table) {
            $table->id();
            $table->json('name');
            $table->boolean('is_active')->default(true);
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('has_printer')->default(false);
            $table->string('print_token', 64)->nullable()->unique();
            $table->timestamps();
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('access_point_id')->nullable()->constrained()->restrictOnDelete();
            // One per submitted sale, so a repeated submission finds the first booking.
            $table->uuid('sale_token')->nullable()->unique();
            $table->index('refunded_at');
        });

        Schema::table('booking_payments', function (Blueprint $table) {
            $table->index('reference');
            $table->index(['recorded_by', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            // MySQL needs an index for the recorded_by foreign key once the composite one is gone.
            $table->index('recorded_by');
            $table->dropIndex(['recorded_by', 'created_at']);
            $table->dropIndex(['reference']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('access_point_id');
            $table->dropUnique(['sale_token']);
            $table->dropColumn('sale_token');
            $table->dropIndex(['refunded_at']);
        });

        Schema::dropIfExists('access_points');
    }
};
