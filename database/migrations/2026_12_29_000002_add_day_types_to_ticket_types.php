<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_types', function (Blueprint $table) {
            // Null = sold on every day of the event.
            $table->json('day_types')->nullable();
        });

        // Tickets point at a custom day by its id; days saved before this have none.
        foreach (DB::table('events')->whereNotNull('special_days')->pluck('special_days', 'id') as $id => $days) {
            $days = array_map(fn (array $day) => $day + ['id' => Str::random(8)], json_decode($days, true) ?: []);
            DB::table('events')->where('id', $id)->update(['special_days' => json_encode($days)]);
        }
    }

    public function down(): void
    {
        Schema::table('ticket_types', function (Blueprint $table) {
            $table->dropColumn('day_types');
        });
    }
};
