<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Messaging\MessageResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// A court booking gets one WhatsApp reminder a few hours before it starts.
class TimeRentalReminderTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(16, 0));
        $this->event = $this->makeRentalEvent();
        $this->date = today()->format('Y-m-d');
    }

    private function book(string $start, array $attributes = [], ?Event $event = null): Booking
    {
        $event ??= $this->event;
        $booking = $this->rentalBooking($event, [$this->rentalSlot($event, $this->date, $start)], array_merge([
            'status' => Booking::STATUS_CONFIRMED,
            'payment_status' => 'partial',
            'total_price' => 15,
            'locale' => 'ar',
        ], $attributes));
        $booking->attendees()->create(['ticket_type_id' => $event->rentalTicketType()->id, 'first_name' => 'Sara', 'last_name' => 'Ali', 'email' => '', 'phone' => '+96891234567']);
        $booking->payments()->create(['payment_method' => 'thawani', 'amount' => 4.5]);

        return $booking;
    }

    private function expectSends(int $times, ?callable $check = null): void
    {
        $this->mock(CustomerMessenger::class, function (MockInterface $mock) use ($times, $check) {
            $mock->shouldReceive('send')->times($times)
                ->withArgs(fn (...$args) => $check ? $check(...$args) : true)
                ->andReturn(new MessageResult(true, MessageResult::WHATSAPP));
        });
    }

    public function test_reminder_sent_once_within_window(): void
    {
        $booking = $this->book('18:00');
        $this->expectSends(1, fn ($to, $message, $type) => $to === '+96891234567'
            && $type === 'booking_reminder'
            && str_contains($message, 'ملعب بادل 1')
            && str_contains($message, '10.500'));

        $this->artisan('rentals:send-reminders')->assertSuccessful();
        $this->artisan('rentals:send-reminders')->assertSuccessful();

        $this->assertNotNull($booking->fresh()->reminder_sent_at);
    }

    public function test_no_reminder_outside_window_or_when_not_confirmed(): void
    {
        $this->book('21:00');                                              // 5 h away
        $this->book('17:00', ['status' => Booking::STATUS_CANCELLED]);     // cancelled
        $this->travelTo(today()->setTime(16, 10));
        $this->book('16:00');                                              // already started
        $tickets = $this->makeRentalEvent(['booking_type' => Event::BOOKING_TYPE_TICKETS, 'slug' => 'tickets-'.uniqid()]);
        $slot = $tickets->timeSlots()->create(['date' => $this->date, 'start_time' => '18:00', 'end_time' => '19:00', 'max_attendees' => 10]);
        Booking::create(['event_id' => $tickets->id, 'time_slot_id' => $slot->id, 'ticket_type_id' => $tickets->rentalTicketType()->id, 'event_date' => $this->date, 'quantity' => 1,
            'ticket_price' => 5, 'services_price' => 0, 'total_price' => 5, 'status' => Booking::STATUS_CONFIRMED, 'payment_status' => 'paid']);

        $this->expectSends(0);

        $this->artisan('rentals:send-reminders')->assertSuccessful();
    }

    public function test_zero_hours_turns_reminders_off(): void
    {
        BookingSetting::set('rental_reminder_hours', '0');
        $this->book('17:00');
        $this->expectSends(0);

        $this->artisan('rentals:send-reminders')->assertSuccessful();
    }
}
