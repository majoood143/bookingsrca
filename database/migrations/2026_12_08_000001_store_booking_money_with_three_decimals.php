<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// OMR has 1000 baisa; these columns rounded to 2 decimals while bookings.total_price keeps 3.
return new class extends Migration
{
    private const REQUIRED = [
        'ticket_types' => ['price'],
        'extra_services' => ['price'],
        'booking_extra_services' => ['price'],
        'booking_payments' => ['amount'],
        'promo_codes' => ['discount_value'],
        'promo_code_usages' => ['discount_amount'],
        'kiosk_card_transactions' => ['amount', 'balance_after'],
    ];

    private const DEFAULT_ZERO = [
        'bookings' => ['discount_amount'],
        'booking_attendees' => ['ticket_price'],
        'kiosk_cards' => ['balance'],
    ];

    public function up(): void
    {
        // 11 digits, not 10, so the largest value that fits today still fits.
        $this->resize(11, 3);
    }

    public function down(): void
    {
        $this->resize(10, 2);
    }

    private function resize(int $total, int $places): void
    {
        foreach (self::REQUIRED as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns, $total, $places) {
                foreach ($columns as $column) {
                    $table->decimal($column, $total, $places)->change();
                }
            });
        }

        foreach (self::DEFAULT_ZERO as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns, $total, $places) {
                foreach ($columns as $column) {
                    $table->decimal($column, $total, $places)->default(0)->change();
                }
            });
        }
    }
};
