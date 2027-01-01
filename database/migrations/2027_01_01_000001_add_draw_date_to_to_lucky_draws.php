<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lucky_draws', function (Blueprint $table) {
            $table->date('draw_date_to')->nullable()->after('draw_date');
        });

        DB::table('lucky_draws')->update(['draw_date_to' => DB::raw('draw_date')]);
    }

    public function down(): void
    {
        Schema::table('lucky_draws', function (Blueprint $table) {
            $table->dropColumn('draw_date_to');
        });
    }
};
