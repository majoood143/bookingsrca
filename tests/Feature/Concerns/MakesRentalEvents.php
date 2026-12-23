<?php

namespace Tests\Feature\Concerns;

use App\Models\Booking;
use App\Models\Event;
use App\Models\TimeSlot;

// A padel court open 16:00–22:00 every day, 60-min slots, 1h/2h, 15.000/h, 30% deposit.
trait MakesRentalEvents
{
    protected function makeRentalEvent(array $attributes = []): Event
    {
        return Event::create(array_merge([
            'title' => ['en' => 'Padel Court 1', 'ar' => 'ملعب بادل 1'],
            'description' => ['en' => 'Court', 'ar' => 'ملعب'],
            'slug' => 'court-'.uniqid(),
            'location' => ['en' => 'Club', 'ar' => 'النادي'],
            'organizer' => ['en' => 'Club', 'ar' => 'النادي'],
            'start_date' => today()->format('Y-m-d'),
            'end_date' => today()->addDays(60)->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 1,
            'booking_type' => Event::BOOKING_TYPE_TIME_RENTAL,
            'rental_slot_minutes' => 60,
            'rental_durations' => [60, 120],
            'rental_opening_hours' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '16:00', 'close' => '22:00']),
            'rental_base_price_per_hour' => 15,
            'rental_payment_mode' => Event::RENTAL_PAYMENT_DEPOSIT,
            'rental_deposit_type' => 'percent',
            'rental_deposit_value' => 30,
        ], $attributes));
    }

    protected function rentalSlot(Event $event, string $date, string $start): TimeSlot
    {
        return $event->timeSlots()->where('date', $date)->where('start_time', $start.':00')->firstOrFail();
    }

    // A booking holding the given slots (pivot rows, first slot on the booking itself).
    protected function rentalBooking(Event $event, array $slots, array $attributes = []): Booking
    {
        $booking = Booking::create(array_merge([
            'event_id' => $event->id,
            'time_slot_id' => $slots[0]->id,
            'ticket_type_id' => $event->rentalTicketType()->id,
            'event_date' => $slots[0]->date,
            'quantity' => 1,
            'ticket_price' => 15 * count($slots),
            'services_price' => 0,
            'total_price' => 15 * count($slots),
            'status' => Booking::STATUS_PENDING,
            'payment_status' => 'pending',
        ], $attributes));

        foreach ($slots as $slot) {
            $booking->timeSlots()->attach($slot->id, ['price' => 15]);
        }

        return $booking;
    }
}
