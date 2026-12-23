<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Mail\BookingConfirmation;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// After booking: the full time range and what is left to pay at the field.
class TimeRentalDisplayTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app()->setLocale('en');
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(9, 0));

        $event = $this->makeRentalEvent();
        $date = today()->addDay()->format('Y-m-d');
        $this->booking = $this->rentalBooking($event, [
            $this->rentalSlot($event, $date, '16:00'),
            $this->rentalSlot($event, $date, '17:00'),
        ], ['total_price' => 35, 'online_amount_due' => 10.5, 'status' => Booking::STATUS_CONFIRMED, 'payment_status' => 'partial', 'locale' => 'en']);
        $this->booking->payments()->create(['payment_method' => 'thawani', 'amount' => 10.5]);
        $this->booking->attendees()->create(['ticket_type_id' => $event->rentalTicketType()->id, 'first_name' => 'Sara', 'last_name' => 'Ali', 'email' => 'sara@example.com', 'phone' => '+96899999999']);
    }

    public function test_time_range_label_spans_all_rental_slots(): void
    {
        $this->assertSame('16:00 - 18:00', $this->booking->fresh()->timeRangeLabel());
    }

    public function test_confirmation_email_shows_range_and_balance(): void
    {
        $html = (new BookingConfirmation($this->booking->fresh()))->render();

        $this->assertStringContainsString('16:00 - 18:00', $html);
        $this->assertStringContainsString(__('event_booking.rental.pay_at_field'), $html);
        $this->assertStringContainsString('24.500', $html);
    }

    public function test_success_page_shows_balance_to_pay_at_field(): void
    {
        $this->get(route('booking.success', $this->booking->booking_reference))
            ->assertOk()
            ->assertSee('16:00 - 18:00')
            ->assertSee(__('event_booking.rental.pay_at_field'))
            ->assertSee('24.500');
    }

    public function test_booking_resource_table_shows_range_for_rentals(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));

        Livewire::test(ListBookings::class)->assertSee('16:00 - 18:00');
    }
}
