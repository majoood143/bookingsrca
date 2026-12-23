<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Livewire\EventBooking;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\SeatAllocationService;
use App\Services\StaffBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Hours past midnight are sold under the evening's day (Thursday 20:00 → 02:00).
class TimeRentalOvernightTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private string $thu;

    private string $fri;

    protected function setUp(): void
    {
        parent::setUp();
        BookingSetting::clearCache();
        $this->travelTo(Carbon::parse('next thursday')->setTime(9, 0));
        $this->thu = today()->format('Y-m-d');
        $this->fri = today()->addDay()->format('Y-m-d');
        $this->event = $this->makeRentalEvent([
            'rental_opening_hours' => ['4' => ['open' => '20:00', 'close' => '02:00']],
        ]);
    }

    private function slotAt(string $date, string $start): TimeSlot
    {
        return $this->rentalSlot($this->event, $date, $start);
    }

    public function test_overnight_hours_make_after_midnight_slots_under_the_evening(): void
    {
        $slots = $this->event->timeSlots()->where('business_date', $this->thu)->orderBy('date')->orderBy('start_time')->get();

        $this->assertSame(['20:00', '21:00', '22:00', '23:00', '00:00', '01:00'], $slots->map(fn ($s) => $s->start_time->format('H:i'))->all());

        $late = $this->slotAt($this->fri, '00:00');
        $this->assertSame($this->thu, $late->business_date->format('Y-m-d'));
        $this->assertTrue($late->isAfterMidnight());
        $this->assertFalse($this->slotAt($this->thu, '23:00')->isAfterMidnight());
    }

    public function test_a_run_across_midnight_is_one_contiguous_booking(): void
    {
        $run = $this->event->rentalRunFrom($this->slotAt($this->thu, '23:00'), 120);

        $this->assertNotNull($run);
        $this->assertSame([$this->slotAt($this->thu, '23:00')->id, $this->slotAt($this->fri, '00:00')->id], $run->pluck('id')->all());

        $priced = DB::transaction(fn () => app(SeatAllocationService::class)->lockAndPriceRental($this->event->id, $run->pluck('id')->all()));
        $this->assertEquals(30.0, $priced['ticketPrice']);
    }

    public function test_price_rule_crossing_midnight_prices_after_midnight_slots(): void
    {
        $this->event->rentalPriceRules()->create(['days_of_week' => [], 'start_time' => '22:00', 'end_time' => '02:00', 'price_per_hour' => 20]);
        $event = $this->event->fresh();

        $this->assertEquals(20.0, $event->rentalSlotPrice($this->slotAt($this->fri, '01:00')));
        $this->assertEquals(15.0, $event->rentalSlotPrice($this->slotAt($this->thu, '21:00')));

        $this->event->rentalPriceRules()->create(['days_of_week' => [4], 'start_time' => '00:00', 'end_time' => '02:00', 'price_per_hour' => 25]);
        $this->assertEquals(25.0, $this->event->fresh()->rentalSlotPrice($this->slotAt($this->fri, '01:00')));
    }

    public function test_daily_sync_keeps_last_nights_future_slots(): void
    {
        $id = $this->slotAt($this->fri, '01:00')->id;

        $this->travelTo(Carbon::parse($this->fri.' 00:30'));
        $this->event->fresh()->syncRentalSlots();

        $this->assertTrue(TimeSlot::whereKey($id)->exists());
    }

    public function test_ticket_slot_business_date_follows_its_date(): void
    {
        $event = $this->makeRentalEvent(['booking_type' => Event::BOOKING_TYPE_TICKETS, 'slug' => 'tickets-'.uniqid()]);
        $slot = $event->timeSlots()->create(['date' => $this->thu, 'start_time' => '10:00', 'end_time' => '11:00', 'max_attendees' => 5]);

        $this->assertSame($this->thu, $slot->fresh()->business_date->format('Y-m-d'));

        $slot->update(['date' => $this->fri]);
        $this->assertSame($this->fri, $slot->fresh()->business_date->format('Y-m-d'));
    }

    public function test_booking_slots_are_in_real_time_order(): void
    {
        $late = $this->slotAt($this->fri, '00:00');
        $evening = $this->slotAt($this->thu, '23:00');
        $booking = $this->rentalBooking($this->event, [$evening, $late], ['status' => Booking::STATUS_CONFIRMED]);
        // Attach order must not matter.
        $booking->timeSlots()->sync([$late->id => ['price' => 15], $evening->id => ['price' => 15]]);

        $booking = $booking->fresh();
        $this->assertSame([$evening->id, $late->id], $booking->timeSlots->pluck('id')->all());
        $this->assertStringStartsWith(BookingSetting::formatTime($evening->start_time), $booking->timeRangeLabel());
    }

    public function test_web_flow_books_across_midnight_under_the_evening(): void
    {
        Mail::fake();
        $this->withoutVite();
        app()->setLocale('en');
        BookingSetting::set('thawani.secret_key', 'sk_test');
        BookingSetting::set('thawani.publishable_key', 'pk_test');
        BookingSetting::set('thawani.test_mode', '1');
        BookingSetting::set('enabled_gateways', json_encode(['thawani']));
        Http::fake(['*checkout/session' => Http::response(['success' => true, 'data' => ['session_id' => 'SESS1']])]);

        Livewire::test(EventBooking::class, ['event' => $this->event])
            ->set('rentalDuration', 120)
            ->call('selectDate', $this->thu)
            ->assertViewHas('timeSlots', fn ($slots) => $slots->pluck('id')->contains($this->slotAt($this->fri, '01:00')->id)
                && $slots->first()->start_time->format('H:i') === '20:00')
            ->assertSee('(after midnight)')
            ->call('selectSlot', $this->slotAt($this->thu, '23:00')->id)
            ->assertSet('step', 5)
            ->assertSet('totalPrice', 30.0)
            ->set('attendees.0.first_name', 'Sara')
            ->set('attendees.0.last_name', 'Ali')
            ->set('attendees.0.phone', '+96899999999')
            ->call('goToPaymentStep')->assertHasNoErrors()
            ->call('submitBooking');

        $booking = Booking::sole();
        $this->assertSame($this->thu, $booking->event_date->format('Y-m-d'));
        $this->assertSame([$this->slotAt($this->thu, '23:00')->id, $this->slotAt($this->fri, '00:00')->id], $booking->timeSlots->pluck('id')->all());
    }

    public function test_bookable_dates_use_the_business_date(): void
    {
        $dates = $this->event->getBookableDates();

        $this->assertContains($this->thu, $dates);
        $this->assertNotContains($this->fri, $dates);
    }

    public function test_staff_rental_accepts_after_midnight_slots_for_the_evening(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]));

        $booking = app(StaffBookingService::class)->createRental(
            ['event_id' => $this->event->id, 'event_date' => $this->thu, 'time_slot_ids' => [$this->slotAt($this->thu, '23:00')->id, $this->slotAt($this->fri, '00:00')->id]],
            ['first_name' => 'Sara', 'last_name' => 'Ali', 'phone' => '+96899999999'],
        );

        $this->assertSame(2, $booking->timeSlots()->count());

        $late = app(StaffBookingService::class)->createRental(
            ['event_id' => $this->event->id, 'event_date' => $this->thu, 'time_slot_ids' => [$this->slotAt($this->fri, '01:00')->id]],
            ['first_name' => 'Ali', 'last_name' => 'Said', 'phone' => '+96898888888'],
        );
        $this->assertSame($this->thu, $late->event_date->format('Y-m-d'));
    }

    public function test_event_form_accepts_overnight_close_up_to_six(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $form = fn (string $close) => Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
            ->fillForm(['rental_opening_hours' => ['4' => ['open' => '20:00', 'close' => $close]]])
            ->call('save');

        $form('02:00')->assertHasNoFormErrors();
        $form('06:00')->assertHasNoFormErrors();
        $form('07:00')->assertHasFormErrors(['rental_opening_hours.4.close']);
        $form('20:00')->assertHasFormErrors(['rental_opening_hours.4.close']);
    }

    public function test_after_midnight_hours_stay_on_sale_after_midnight(): void
    {
        $this->travelTo(Carbon::parse($this->fri.' 00:30'));
        app()->setLocale('en');

        $this->assertContains($this->thu, $this->event->fresh()->getBookableDates());

        Livewire::test(EventBooking::class, ['event' => $this->event->fresh()])
            ->set('rentalDuration', 60)
            ->call('selectDate', $this->thu)
            ->assertViewHas('timeSlots', fn ($slots) => $slots->pluck('id')->all() === [$this->slotAt($this->fri, '01:00')->id])
            ->call('selectSlot', $this->slotAt($this->fri, '01:00')->id)
            ->assertSet('step', 5);
    }

    public function test_booking_time_says_after_midnight_and_next_day(): void
    {
        app()->setLocale('en');
        $acrossMidnight = $this->rentalBooking($this->event, [$this->slotAt($this->thu, '23:00'), $this->slotAt($this->fri, '00:00')]);
        $afterMidnight = $this->rentalBooking($this->event, [$this->slotAt($this->fri, '00:00'), $this->slotAt($this->fri, '01:00')], ['event_date' => $this->thu]);

        $this->assertStringEndsWith('(next day)', $acrossMidnight->fresh()->timeRangeLabel());
        $this->assertStringContainsString('(after midnight)', $afterMidnight->fresh()->timeRangeLabel());
        $this->assertStringNotContainsString('(next day)', $afterMidnight->fresh()->timeRangeLabel());
    }

    public function test_sync_replaces_a_stray_slot_past_the_horizon_instead_of_failing(): void
    {
        // An unbooked slot kept past a shortened horizon, sitting on an hour the new grid wants.
        $this->slotAt($this->fri, '00:00')->update(['business_date' => $this->fri]);
        BookingSetting::set('rental_booking_horizon_days', '0');

        $this->event->fresh()->syncRentalSlots();

        $this->assertSame($this->thu, $this->slotAt($this->fri, '00:00')->business_date->format('Y-m-d'));
    }

    public function test_a_hand_made_court_slot_still_sells_one_booking(): void
    {
        // e.g. from the Time Slots admin page, which knows nothing about courts.
        $slot = $this->event->timeSlots()->create(['date' => $this->fri, 'start_time' => '10:00', 'end_time' => '11:00', 'max_attendees' => 50, 'is_active' => true]);
        $this->assertSame(1, $slot->fresh()->max_attendees);

        $slot->update(['max_attendees' => 20]);
        $this->assertSame(1, $slot->fresh()->max_attendees);
    }
}
