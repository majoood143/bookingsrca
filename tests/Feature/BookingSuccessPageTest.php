<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\TicketType;
use App\Models\TimeSlot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// The success page loads before the queue worker builds the ticket assets.
class BookingSuccessPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_qr_is_shown_and_downloadable_before_the_queue_runs(): void
    {
        Queue::fake();
        Storage::fake('public');

        $event = Event::create([
            'title' => ['en' => 'Test Event', 'ar' => 'فعالية'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'test-event',
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => 'Org',
            'start_date' => now()->addDay()->format('Y-m-d'),
            'end_date' => now()->addMonth()->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
        ]);
        $slot = TimeSlot::create([
            'event_id' => $event->id,
            'date' => now()->addDay()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '11:00',
            'max_attendees' => 10,
            'is_active' => true,
        ]);
        $type = TicketType::create([
            'event_id' => $event->id,
            'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 0,
            'quantity_available' => 100,
            'is_active' => true,
        ]);
        $booking = Booking::create([
            'event_id' => $event->id,
            'time_slot_id' => $slot->id,
            'ticket_type_id' => $type->id,
            'event_date' => $slot->date,
            'quantity' => 1,
            'ticket_price' => 0,
            'services_price' => 0,
            'total_price' => 0,
            'source' => 'online',
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
        $attendee = BookingAttendee::create([
            'booking_id' => $booking->id,
            'ticket_type_id' => $type->id,
            'ticket_price' => 0,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
        ]);

        $this->get(route('booking.success', $booking->booking_reference))
            ->assertOk()
            ->assertSee('qr-codes/'.$attendee->ticket_number.'.png', false)
            ->assertSee('download="'.$attendee->ticket_number.'.png"', false)
            ->assertSee(__('event_booking.success.preparing_ticket'));

        Storage::disk('public')->assertExists('qr-codes/'.$attendee->ticket_number.'.png');

        // Once the worker has built the PDF the page stops polling.
        $attendee->refresh()->update(['pdf_path' => 'tickets/x.pdf']);
        $this->get(route('booking.success', $booking->booking_reference))
            ->assertSee('tickets/x.pdf', false)
            ->assertDontSee('data-pending', false)
            ->assertDontSee(__('event_booking.email.extra_services'));

        // Services belong to the booking: listed with their count, and shared once it has several tickets.
        $service = fn (string $name) => ExtraService::create([
            'event_id' => $event->id,
            'name' => ['en' => $name, 'ar' => $name],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 2,
            'is_active' => true,
        ]);
        $booking->extraServices()->attach($service('Circus')->id, ['quantity' => 2, 'price' => 2]);
        $service('Unbought ride');
        $this->get(route('booking.success', $booking->booking_reference))
            ->assertSeeInOrder([__('event_booking.email.extra_services'), 'Circus', '× 2'])
            ->assertDontSee('Unbought ride')
            ->assertDontSee(__('event_booking.success.services_shared'));

        $attendee->replicate(['ticket_number', 'qr_code', 'pdf_path'])->save();
        $this->get(route('booking.success', $booking->booking_reference))
            ->assertSee(__('event_booking.success.services_shared'));
    }
}
