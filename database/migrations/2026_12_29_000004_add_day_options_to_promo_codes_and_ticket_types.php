<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            // Null = works on every day, as on ticket_types.
            $table->json('day_types')->nullable();
        });

        Schema::table('ticket_types', function (Blueprint $table) {
            // On a day none of the required tickets is sold, sell this one alone.
            $table->boolean('dependency_optional_by_day')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropColumn('day_types');
        });

        Schema::table('ticket_types', function (Blueprint $table) {
            $table->dropColumn('dependency_optional_by_day');
        });
    }
};
