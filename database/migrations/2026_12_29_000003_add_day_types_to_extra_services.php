<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('extra_services', function (Blueprint $table) {
            // Null = sold on every day of the event, as on ticket_types.
            $table->json('day_types')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('extra_services', function (Blueprint $table) {
            $table->dropColumn('day_types');
        });
    }
};
