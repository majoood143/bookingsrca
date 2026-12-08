<?php

namespace Tests\Feature;

use App\Mail\AllTickets;
use App\Mail\BookingConfirmation;
use App\Mail\IndividualTicket;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TicketType;
use App\Models\TimeSlot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// General settings → Booking Rules → "Show FREE for free tickets".
class FreeTicketLabelTest extends TestCase
{
    use RefreshDatabase;

    private function amount(float $amount, bool $free = true): string
    {
        return trim(view('partials.currency-amount', ['amount' => $amount, 'free' => $free])->render());
    }

    private function bookingWithTotal(float $total, string $locale): Booking
    {
        $event = Event::create([
            'title' => ['en' => 'Open Day', 'ar' => 'يوم مفتوح'],
            'description' => ['en' => 'd', 'ar' => 'و'],
            'slug' => 'open-day-'.uniqid(),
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

        $ticketType = TicketType::create([
            'event_id' => $event->id,
            'name' => ['en' => 'Kids', 'ar' => 'أطفال'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => $total,
            'quantity_available' => 100,
            'is_active' => true,
        ]);

        return Booking::create([
            'event_id' => $event->id,
            'ticket_type_id' => $ticketType->id,
            'time_slot_id' => $slot->id,
            'event_date' => $slot->date,
            'quantity' => 1,
            'ticket_price' => $total,
            'services_price' => 0,
            'total_price' => $total,
            'source' => 'online',
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'locale' => $locale,
        ]);
    }

    public function test_zero_price_shows_free_in_english_and_arabic_by_default(): void
    {
        app()->setLocale('en');
        $this->assertSame('Free', $this->amount(0));

        app()->setLocale('ar');
        $this->assertSame('مجاني', $this->amount(0));
    }

    public function test_paid_price_and_unflagged_zero_amounts_are_not_labelled_free(): void
    {
        $this->assertStringContainsString('15.000', $this->amount(15));
        $this->assertStringContainsString('0.000', $this->amount(0, free: false));
    }

    public function test_turning_the_setting_off_shows_zero_amount(): void
    {
        BookingSetting::set('show_free_label', 'false');

        $this->assertStringContainsString('0.000', $this->amount(0));
        $this->assertStringNotContainsString('Free', $this->amount(0));
    }

    public function test_confirmation_email_shows_free_for_zero_total(): void
    {
        // The email's labels follow the app locale at send time.
        app()->setLocale('en');
        $en = (new BookingConfirmation($this->bookingWithTotal(0, 'en')))->render();
        $this->assertStringContainsString('Free', $en);

        app()->setLocale('ar');
        $ar = (new BookingConfirmation($this->bookingWithTotal(0, 'ar')))->render();
        $this->assertStringContainsString('مجاني', $ar);

        app()->setLocale('en');
        $paid = (new BookingConfirmation($this->bookingWithTotal(15, 'en')))->render();
        $this->assertStringContainsString('15.000', $paid);
        $this->assertStringNotContainsString('Free', $paid);

        BookingSetting::set('show_free_label', 'false');
        $off = (new BookingConfirmation($this->bookingWithTotal(0, 'en')))->render();
        $this->assertStringContainsString('0.000', $off);
        $this->assertStringNotContainsString('Free', $off);
    }

    public function test_booking_emails_use_the_customers_language_not_the_app_default(): void
    {
        app()->setLocale('ar');
        $en = (new BookingConfirmation($this->bookingWithTotal(0, 'en')))->render();
        $this->assertStringContainsString('Total Amount', $en);
        $this->assertStringContainsString('Free', $en);
        $this->assertStringNotContainsString('المبلغ الإجمالي', $en);
        $this->assertSame('ar', app()->getLocale());

        app()->setLocale('en');
        $ar = (new BookingConfirmation($this->bookingWithTotal(0, 'ar')))->render();
        $this->assertStringContainsString('المبلغ الإجمالي', $ar);
        $this->assertStringContainsString('مجاني', $ar);

        $booking = $this->bookingWithTotal(0, 'en');
        $this->assertSame('en', (new AllTickets($booking))->locale);
        $attendee = BookingAttendee::create([
            'booking_id' => $booking->id,
            'ticket_type_id' => $booking->ticket_type_id,
            'ticket_price' => 0,
            'first_name' => 'Sara',
            'last_name' => 'Ali',
            'email' => 'sara@example.com',
        ]);
        $this->assertSame('en', (new IndividualTicket($attendee))->locale);
    }
}
