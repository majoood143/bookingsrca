<?php

namespace Tests\Feature;

use App\Livewire\EventBooking;
use App\Livewire\Kiosk\KioskBooking;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\Kiosk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Customers book a field by the hour on the web and at the kiosk.
class TimeRentalBookingFlowTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutVite();
        app()->setLocale('en');
        BookingSetting::clearCache();
        BookingSetting::set('thawani.secret_key', 'sk_test');
        BookingSetting::set('thawani.publishable_key', 'pk_test');
        BookingSetting::set('thawani.test_mode', '1');
        BookingSetting::set('enabled_gateways', json_encode(['thawani']));
        Http::fake(['*checkout/session' => Http::response(['success' => true, 'data' => ['session_id' => 'SESS1']])]);
        $this->travelTo(today()->setTime(9, 0));

        $this->event = $this->makeRentalEvent();
        $this->event->rentalPriceRules()->create(['days_of_week' => null, 'start_time' => '17:00', 'end_time' => '22:00', 'price_per_hour' => 20]);
        $this->date = today()->addDay()->format('Y-m-d');
    }

    private function slotId(string $start): int
    {
        return $this->rentalSlot($this->event, $this->date, $start)->id;
    }

    private function toDetails(int $duration = 120, string $start = '16:00')
    {
        return Livewire::test(EventBooking::class, ['event' => $this->event])
            ->set('rentalDuration', $duration)
            ->call('selectDate', $this->date)
            ->call('selectSlot', $this->slotId($start));
    }

    private function fillBooker($test)
    {
        return $test->set('attendees.0.first_name', 'Sara')
            ->set('attendees.0.last_name', 'Ali')
            ->set('attendees.0.phone', '+96899999999');
    }

    public function test_customer_books_two_hours_and_one_booking_holds_both_slots(): void
    {
        $test = $this->toDetails()->assertSet('step', 5)->assertSet('totalPrice', 35.0);

        $this->fillBooker($test)->call('goToPaymentStep')->assertHasNoErrors()->assertSet('step', 6)
            ->call('submitBooking');

        $booking = Booking::sole();
        $this->assertSame([$this->slotId('16:00'), $this->slotId('17:00')], $booking->timeSlots->pluck('id')->all());
        $this->assertSame($this->slotId('16:00'), $booking->time_slot_id);
        $this->assertSame(1, $booking->quantity);
        $this->assertSame(35.0, (float) $booking->total_price);
        $this->assertSame(10.5, $booking->amountDueOnline());
        $this->assertSame(1, $booking->attendees()->count());
        $this->assertSame('SESS1', $booking->payment_session_id);
    }

    public function test_thawani_session_for_deposit_rental_has_one_line_for_the_deposit(): void
    {
        $this->fillBooker($this->toDetails())->call('goToPaymentStep')->call('submitBooking');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), 'checkout/session')
            && $request['products'] === [['name' => 'Field rental deposit', 'quantity' => 1, 'unit_amount' => 10500]]);
    }

    public function test_duration_that_runs_past_closing_is_refused(): void
    {
        $this->toDetails(120, '21:00')->assertSet('step', 2)->assertSet('selectedSlot', null);
    }

    public function test_tampered_duration_not_in_allowed_list_is_refused(): void
    {
        $this->toDetails(180)->assertSet('step', 2);
        $this->assertSame(0, Booking::count());
    }

    public function test_taken_second_hour_blocks_the_start(): void
    {
        $this->rentalBooking($this->event, [$this->rentalSlot($this->event, $this->date, '17:00')]);

        $this->toDetails(120, '16:00')->assertSet('step', 2);
        $this->toDetails(60, '16:00')->assertSet('step', 5);
    }

    public function test_rental_flow_skips_ticket_step_both_ways(): void
    {
        ExtraService::create(['event_id' => $this->event->id, 'name' => ['en' => 'Ball', 'ar' => 'كرة'], 'price' => 2, 'is_active' => true, 'quantity_available' => 50]);

        $test = $this->toDetails()->assertSet('step', 4);
        $test->call('previousStep')->assertSet('step', 2);
    }

    public function test_extras_can_exceed_one_and_are_priced_once(): void
    {
        $rackets = ExtraService::create(['event_id' => $this->event->id, 'name' => ['en' => 'Racket', 'ar' => 'مضرب'], 'price' => 1, 'is_active' => true, 'quantity_available' => 50]);
        $typeId = $this->event->rentalTicketType()->id;

        $test = $this->toDetails()
            ->call('incrementServiceQty', $typeId, $rackets->id)
            ->call('incrementServiceQty', $typeId, $rackets->id)
            ->assertSet('totalPrice', 37.0)
            ->call('nextStep');

        $this->fillBooker($test)->call('goToPaymentStep')->call('submitBooking');

        $this->assertSame(37.0, (float) Booking::sole()->total_price);
        $this->assertSame(2, (int) Booking::sole()->extraServices->first()->pivot->quantity);
    }

    public function test_booker_needs_name_and_phone_only(): void
    {
        $this->toDetails()->set('attendees.0.first_name', 'Sara')->call('goToPaymentStep')
            ->assertHasErrors(['attendees.0.last_name', 'attendees.0.phone'])
            ->assertHasNoErrors(['attendees.0.email', 'attendees.0.gender', 'attendees.0.identity_number']);
    }

    public function test_booking_cutoff_applies_to_the_start_slot(): void
    {
        $this->event->update(['booking_cutoff_enabled' => true, 'booking_cutoff_value' => 2, 'booking_cutoff_unit' => 'hours']);
        $this->travelTo(today()->addDay()->setTime(15, 0));

        $this->toDetails(60, '16:00')->assertSet('step', 2);
    }

    public function test_kiosk_rental_charges_full_amount_and_enforces_capacity(): void
    {
        $kiosk = Kiosk::create(['name' => 'K', 'code' => 'k1', 'event_id' => $this->event->id, 'is_active' => true, 'idle_timeout_seconds' => 90, 'enabled_payment_methods' => ['pay_at_counter'], 'reader_connected' => true]);
        $this->rentalBooking($this->event, [$this->rentalSlot($this->event, $this->date, '19:00')]);

        $test = Livewire::test(KioskBooking::class, ['kiosk' => $kiosk])
            ->set('rentalDuration', 60)
            ->call('selectDate', $this->date)
            ->call('selectSlot', $this->slotId('19:00'))
            ->assertSet('step', 2)
            ->call('selectSlot', $this->slotId('16:00'));

        $this->fillBooker($test)->call('payAtCounter');

        $booking = Booking::where('source', 'kiosk')->sole();
        $this->assertSame(15.0, $booking->amountDueOnline());
    }

    public function test_customer_sees_durations_range_and_what_is_paid_at_the_field(): void
    {
        Livewire::test(EventBooking::class, ['event' => $this->event])
            ->call('selectDate', $this->date)
            ->assertSee('1 h')->assertSee('2 h');

        $this->fillBooker($this->toDetails())->call('goToPaymentStep')
            ->assertSee('16:00 - 18:00')
            ->assertSee(__('event_booking.rental.pay_at_field'))
            ->assertSee('24.500');
    }
}
