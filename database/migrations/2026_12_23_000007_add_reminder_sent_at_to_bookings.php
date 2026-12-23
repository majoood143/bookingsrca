<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            // When the court reminder went out; the 5-minute sweep skips bookings that have it.
            $table->timestamp('reminder_sent_at')->nullable();
            $table->index(['status', 'reminder_sent_at']);
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['status', 'reminder_sent_at']);
            $table->dropColumn('reminder_sent_at');
        });
    }
};
