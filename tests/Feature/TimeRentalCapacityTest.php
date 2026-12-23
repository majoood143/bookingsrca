<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Services\ThawaniService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// One rental booking holds several slots; each of them is full while it does.
class TimeRentalCapacityTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(9, 0));
        $this->event = $this->makeRentalEvent();
        $this->date = today()->addDay()->format('Y-m-d');
    }

    private function slot(string $start): TimeSlot
    {
        return $this->rentalSlot($this->event, $this->date, $start);
    }

    public function test_a_two_hour_rental_fills_both_slots_once(): void
    {
        $this->rentalBooking($this->event, [$this->slot('18:00'), $this->slot('19:00')]);

        $this->assertSame(0, $this->slot('18:00')->getRemainingCapacity());
        $this->assertSame(0, $this->slot('19:00')->getRemainingCapacity());
        $this->assertSame(1, $this->slot('18:00')->getActiveBookedQuantity());
        $this->assertSame(1, $this->slot('20:00')->getRemainingCapacity());
    }

    public function test_cancelling_frees_every_linked_slot(): void
    {
        $booking = $this->rentalBooking($this->event, [$this->slot('18:00'), $this->slot('19:00')]);

        $booking->cancel('expired');

        $this->assertSame(1, $this->slot('18:00')->getRemainingCapacity());
        $this->assertSame(1, $this->slot('19:00')->getRemainingCapacity());
    }

    public function test_failed_payment_frees_every_linked_slot(): void
    {
        $this->rentalBooking($this->event, [$this->slot('18:00'), $this->slot('19:00')], ['payment_status' => 'failed']);

        $this->assertSame(1, $this->slot('19:00')->getRemainingCapacity());
    }

    public function test_confirm_and_cancel_move_current_bookings_on_every_linked_slot(): void
    {
        $booking = $this->rentalBooking($this->event, [$this->slot('18:00'), $this->slot('19:00')]);

        $booking->confirm(notify: false);
        $this->assertSame(1, (int) $this->slot('18:00')->current_bookings);
        $this->assertSame(1, (int) $this->slot('19:00')->current_bookings);

        $booking->fresh()->cancel();
        $this->assertSame(0, (int) $this->slot('19:00')->current_bookings);
    }

    public function test_late_payment_on_cancelled_rental_with_a_taken_slot_is_not_recovered(): void
    {
        $booking = $this->rentalBooking($this->event, [$this->slot('18:00'), $this->slot('19:00')]);
        $booking->cancel('expired');
        $this->rentalBooking($this->event, [$this->slot('19:00')], ['status' => Booking::STATUS_CONFIRMED, 'payment_status' => 'paid']);

        $action = app(ThawaniService::class)->decidePaidAction($booking->fresh());

        $this->assertSame(ThawaniService::ACTION_NO_CAPACITY, $action);
    }

    public function test_late_payment_on_cancelled_rental_with_free_slots_is_recovered(): void
    {
        $booking = $this->rentalBooking($this->event, [$this->slot('18:00'), $this->slot('19:00')]);
        $booking->cancel('expired');

        $this->assertSame(ThawaniService::ACTION_RECOVER, app(ThawaniService::class)->decidePaidAction($booking->fresh()));
    }

    public function test_a_day_with_every_slot_held_by_rentals_is_sold_out(): void
    {
        $this->rentalBooking($this->event, [$this->slot('16:00'), $this->slot('17:00')]);
        $this->rentalBooking($this->event, [$this->slot('18:00'), $this->slot('19:00')]);
        $this->assertNotContains($this->date, $this->event->getSoldOutDates());

        $this->rentalBooking($this->event, [$this->slot('20:00'), $this->slot('21:00')]);
        $this->assertContains($this->date, $this->event->getSoldOutDates());
    }

    public function test_rental_reschedule_is_refused(): void
    {
        $booking = $this->rentalBooking($this->event, [$this->slot('18:00')]);

        $this->expectExceptionMessage(__('booking.reschedule.rental'));

        $booking->reschedule($this->slot('20:00')->id);
    }

    public function test_ticket_event_capacity_unchanged(): void
    {
        $event = $this->makeRentalEvent(['booking_type' => Event::BOOKING_TYPE_TICKETS, 'max_attendees' => 50]);
        $type = TicketType::create(['event_id' => $event->id, 'name' => ['en' => 'A', 'ar' => 'أ'], 'price' => 2, 'quantity_available' => 100, 'is_active' => true]);
        $slot = TimeSlot::create(['event_id' => $event->id, 'date' => $this->date, 'start_time' => '10:00', 'end_time' => '11:00', 'max_attendees' => 10, 'is_active' => true]);
        Booking::create([
            'event_id' => $event->id, 'time_slot_id' => $slot->id, 'ticket_type_id' => $type->id, 'event_date' => $this->date,
            'quantity' => 3, 'ticket_price' => 6, 'services_price' => 0, 'total_price' => 6, 'status' => 'confirmed', 'payment_status' => 'paid',
        ]);

        $this->assertSame(7, $slot->fresh()->getRemainingCapacity());
    }
}
