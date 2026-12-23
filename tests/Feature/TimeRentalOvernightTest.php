<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TimeSlot;
use App\Services\SeatAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
}
