<?php

namespace Tests\Feature;

use App\Filament\Pages\AttendeeCheckIn;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use App\Support\QrCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class BookingSummaryPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_attendee_has_a_scannable_ticket_qr(): void
    {
        Queue::fake();
        $booking = $this->booking(2);

        $html = view('bookings.summary-pdf', ['booking' => $booking, 'qrCode' => '', 'headerBg' => null])->render();

        foreach ($booking->attendees as $attendee) {
            $this->assertStringContainsString(QrCode::dataUri($attendee->ticket_number, 260), $html);
        }

        $pdf = $booking->generateSummaryPdf();
        $this->assertStringStartsWith('%PDF', (string) $pdf);
    }

    public function test_header_qr_link_opens_the_booking_at_check_in(): void
    {
        Queue::fake();
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        BookingSetting::clearCache();
        $booking = $this->booking(2);
        $scan = fn (string $code) => Livewire::test(AttendeeCheckIn::class)->set('data.code', $code)->call('search');

        $scan(route('booking.success', $booking->booking_reference))->assertSet('booking.id', $booking->id);
        $scan(route('booking.success', 'BK-UNKNOWN1'))->assertSet('booking', null);

        // With the camera on, a code shared by several people admits nobody; staff choose from the list.
        $booking->event->update(['checkin_mode' => 'auto']);
        $scan(route('booking.success', $booking->booking_reference))
            ->assertSet('booking.id', $booking->id)
            ->assertSet('scanResult.status', 'warning');
        $this->assertSame(0, $booking->attendees()->where('checked_in', true)->count());

        // A booking for one person is admitted straight away.
        $single = $this->booking(1);
        $single->event->update(['checkin_mode' => 'auto']);
        $scan(route('booking.success', $single->booking_reference))->assertSet('scanResult.status', 'success');
        $this->assertTrue($single->attendees()->first()->checked_in);
    }

    private function booking(int $tickets): Booking
    {
        $event = Event::create([
            'title' => ['en' => 'Expo', 'ar' => 'معرض'], 'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'expo-'.uniqid(), 'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'منظم'], 'start_date' => today()->format('Y-m-d'),
            'end_date' => today()->format('Y-m-d'), 'status' => 'published', 'max_attendees' => 100,
        ]);
        $type = TicketType::create([
            'event_id' => $event->id, 'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''], 'price' => 2, 'quantity_available' => 100, 'is_active' => true,
        ]);
        $slot = TimeSlot::create([
            'event_id' => $event->id, 'date' => today()->format('Y-m-d'),
            'start_time' => '10:00', 'end_time' => '18:00', 'max_attendees' => 100, 'is_active' => true,
        ]);
        $booking = Booking::create([
            'event_id' => $event->id, 'time_slot_id' => $slot->id, 'ticket_type_id' => $type->id,
            'event_date' => today()->format('Y-m-d'), 'quantity' => $tickets, 'ticket_price' => 2 * $tickets,
            'services_price' => 0, 'total_price' => 2 * $tickets, 'status' => 'confirmed', 'payment_status' => 'paid',
        ]);
        foreach (range(1, $tickets) as $n) {
            BookingAttendee::create([
                'booking_id' => $booking->id, 'ticket_type_id' => $type->id, 'ticket_price' => 2,
                'first_name' => 'عائشة بنت أحمد بن محمد', 'last_name' => 'الشحي', 'email' => 'guest@example.com', 'phone' => '95512928',
            ]);
        }

        return $booking->load('attendees');
    }
}
