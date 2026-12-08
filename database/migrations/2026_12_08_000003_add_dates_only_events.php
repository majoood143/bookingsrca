<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('dates_only')->default(false);
            $table->unsignedInteger('daily_capacity')->nullable();
        });

        Schema::table('time_slots', function (Blueprint $table) {
            $table->boolean('is_all_day')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('time_slots', fn (Blueprint $table) => $table->dropColumn('is_all_day'));
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn(['dates_only', 'daily_capacity']));
    }
};
