<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_points', function (Blueprint $table) {
            $table->boolean('print_by_default')->default(true)->after('browser_print');
            $table->boolean('check_in_by_default')->default(true)->after('print_by_default');
            $table->unsignedTinyInteger('ticket_copies')->default(1)->after('check_in_by_default');
            $table->boolean('print_receipt')->default(false)->after('ticket_copies');
        });
    }

    public function down(): void
    {
        Schema::table('access_points', function (Blueprint $table) {
            $table->dropColumn(['print_by_default', 'check_in_by_default', 'ticket_copies', 'print_receipt']);
        });
    }
};
