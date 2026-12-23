<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every slot a time-rental booking holds (a 2h booking = 2 rows).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_time_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->foreignId('time_slot_id')->constrained()->restrictOnDelete();
            $table->decimal('price', 10, 3);
            $table->timestamps();

            $table->unique(['booking_id', 'time_slot_id']);
            $table->index('time_slot_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_time_slots');
    }
};
