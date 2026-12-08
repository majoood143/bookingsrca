<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedInteger('entries_per_ticket')->default(1); // 0 = unlimited
            $table->unsignedInteger('reentry_wait_minutes')->default(5);
            $table->string('gate_token')->nullable()->unique();
        });

        Schema::create('ticket_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_attendee_id')->constrained()->cascadeOnDelete();
            $table->timestamp('entered_at');
        });

        // Everyone already checked in has entered once.
        DB::table('ticket_entries')->insertUsing(
            ['booking_attendee_id', 'entered_at'],
            DB::table('booking_attendees')
                ->where('checked_in', true)
                ->selectRaw('id, coalesce(checked_in_at, updated_at, created_at, current_timestamp)')
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_entries');
        Schema::table('events', function (Blueprint $table) {
            $table->dropUnique(['gate_token']);
            $table->dropColumn(['entries_per_ticket', 'reentry_wait_minutes', 'gate_token']);
        });
    }
};
