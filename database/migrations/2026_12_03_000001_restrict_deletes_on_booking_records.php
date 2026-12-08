<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bookings, their payments, attendees, services and gateway logs are money records:
 * deleting an event, slot, ticket type or service must be refused while they exist,
 * not silently take them along (they were all `cascadeOnDelete`). AUDIT #24.
 */
return new class extends Migration
{
    /** [table, column, parent table] */
    private const LINKS = [
        ['bookings', 'event_id', 'events'],
        ['bookings', 'time_slot_id', 'time_slots'],
        ['bookings', 'ticket_type_id', 'ticket_types'],
        ['booking_attendees', 'ticket_type_id', 'ticket_types'],
        ['booking_extra_services', 'extra_service_id', 'extra_services'],
        ['booking_payments', 'booking_id', 'bookings'],
        ['payment_gateway_logs', 'booking_id', 'bookings'],
    ];

    public function up(): void
    {
        $this->relink(restrict: true);
    }

    public function down(): void
    {
        $this->relink(restrict: false);
    }

    private function relink(bool $restrict): void
    {
        foreach (self::LINKS as [$table, $column, $parent]) {
            Schema::table($table, function (Blueprint $table) use ($column, $parent, $restrict) {
                $table->dropForeign([$column]);
                $foreign = $table->foreign($column)->references('id')->on($parent);
                $restrict ? $foreign->restrictOnDelete() : $foreign->cascadeOnDelete();
            });
        }
    }
};
