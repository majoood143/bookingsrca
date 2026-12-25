<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// How the last send that staff asked for went (Booking::SEND_*). Null = staff did not ask for one.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('ticket_message_status', 10)->nullable();
            $table->string('ticket_email_status', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['ticket_message_status', 'ticket_email_status']);
        });
    }
};
