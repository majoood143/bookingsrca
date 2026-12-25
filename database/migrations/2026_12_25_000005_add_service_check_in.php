<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('extra_services', function (Blueprint $table) {
            $table->boolean('requires_checkin')->default(false);
        });

        Schema::create('service_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extra_service_id')->constrained()->restrictOnDelete();
            $table->foreignId('booking_attendee_id')->constrained()->cascadeOnDelete();
            $table->timestamp('entered_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_entries');
        Schema::table('extra_services', function (Blueprint $table) {
            $table->dropColumn('requires_checkin');
        });
    }
};
