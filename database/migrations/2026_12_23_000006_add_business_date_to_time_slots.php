<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The day a slot is sold under: = date, except a court's after-midnight hours,
// which belong to the evening before.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_slots', function (Blueprint $table) {
            $table->date('business_date')->nullable()->after('date');
            $table->index(['event_id', 'business_date']);
        });

        DB::table('time_slots')->update(['business_date' => DB::raw('date')]);
    }

    public function down(): void
    {
        Schema::table('time_slots', function (Blueprint $table) {
            $table->dropIndex(['event_id', 'business_date']);
            $table->dropColumn('business_date');
        });
    }
};
