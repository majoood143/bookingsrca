<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SMS that wait for the laptop script (sms-agent/) to fetch them and send them through the phone. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->text('queued_text')->nullable()->comment('Encrypted; emptied once the message is settled');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('claimed_at')->nullable();

            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->dropIndex(['status', 'expires_at']);
            $table->dropConstrainedForeignId('booking_id');
            $table->dropColumn(['queued_text', 'expires_at', 'claimed_at']);
        });
    }
};
