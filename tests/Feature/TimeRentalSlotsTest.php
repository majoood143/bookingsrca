<?php

namespace Tests\Feature;

use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Rental events get their hourly slots generated from opening hours.
class TimeRentalSlotsTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(9, 0));
    }

    public function test_saving_a_rental_event_creates_hourly_slots_with_capacity_one(): void
    {
        $event = $this->makeRentalEvent();

        $slots = $event->timeSlots()->where('date', today()->format('Y-m-d'))->orderBy('start_time')->get();

        $this->assertSame(['16:00', '17:00', '18:00', '19:00', '20:00', '21:00'], $slots->map(fn ($s) => $s->start_time->format('H:i'))->all());
        $this->assertSame('22:00', $slots->last()->end_time->format('H:i'));
        $this->assertTrue($slots->every(fn ($s) => $s->max_attendees === 1 && $s->is_active));
    }

    public function test_sync_is_idempotent(): void
    {
        $event = $this->makeRentalEvent();
        $count = $event->timeSlots()->count();

        $event->syncRentalSlots();
        $event->update(['rental_base_price_per_hour' => 20]);

        $this->assertSame($count, $event->timeSlots()->count());
    }

    public function test_slots_stop_at_booking_horizon(): void
    {
        BookingSetting::set('rental_booking_horizon_days', '3');

        $event = $this->makeRentalEvent();

        $this->assertTrue($event->timeSlots()->where('date', today()->addDays(3)->format('Y-m-d'))->exists());
        $this->assertFalse($event->timeSlots()->where('date', today()->addDays(4)->format('Y-m-d'))->exists());
    }

    public function test_closing_at_midnight_makes_a_last_slot_until_midnight(): void
    {
        $event = $this->makeRentalEvent([
            'rental_opening_hours' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '22:00', 'close' => '24:00']),
        ]);

        $this->assertSame(2, $event->timeSlots()->where('date', today()->format('Y-m-d'))->count());
    }

    public function test_closed_weekday_gets_no_slots(): void
    {
        $hours = array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '16:00', 'close' => '22:00']);
        $hours[(string) today()->addDay()->dayOfWeek] = null;

        $event = $this->makeRentalEvent(['rental_opening_hours' => $hours]);

        $this->assertFalse($event->timeSlots()->where('date', today()->addDay()->format('Y-m-d'))->exists());
        $this->assertTrue($event->timeSlots()->where('date', today()->format('Y-m-d'))->exists());
    }

    public function test_changing_hours_keeps_booked_slots_and_deactivates_them(): void
    {
        $event = $this->makeRentalEvent();
        $date = today()->addDay()->format('Y-m-d');
        $booked = $this->rentalSlot($event, $date, '21:00');
        $this->rentalBooking($event, [$booked]);

        $event->update(['rental_opening_hours' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '16:00', 'close' => '20:00'])]);

        $this->assertFalse($booked->fresh()->is_active);
        $this->assertFalse($event->timeSlots()->where('date', $date)->where('start_time', '20:00:00')->exists());
        $this->assertSame(4, $event->timeSlots()->where('date', $date)->where('is_active', true)->count());
    }

    public function test_rental_ticket_type_is_one_hidden_system_type(): void
    {
        $event = $this->makeRentalEvent();

        $type = $event->rentalTicketType();

        $this->assertTrue($type->is_system);
        $this->assertFalse($type->is_active);
        $this->assertTrue($type->is($event->rentalTicketType()));
        $this->assertSame(1, TicketType::where('event_id', $event->id)->count());
    }

    public function test_rental_slots_are_sellable_for_the_booking_flow(): void
    {
        $event = $this->makeRentalEvent();

        $this->assertContains(today()->format('Y-m-d'), $event->getBookableDates());
    }

    public function test_sync_command_extends_the_window_day_by_day(): void
    {
        BookingSetting::set('rental_booking_horizon_days', '2');
        $event = $this->makeRentalEvent();
        $this->travel(1)->days();

        $this->artisan('rentals:sync-slots')->assertSuccessful();

        $this->assertTrue($event->timeSlots()->where('date', today()->addDays(2)->format('Y-m-d'))->exists());
    }

    public function test_ticket_events_are_untouched_by_rental_sync(): void
    {
        $event = $this->makeRentalEvent(['booking_type' => Event::BOOKING_TYPE_TICKETS]);

        $this->assertSame(0, $event->timeSlots()->count());
    }

    private function startsOn(Event $event, string $businessDate): array
    {
        return $event->timeSlots()->where('business_date', $businessDate)->orderBy('date')->orderBy('start_time')
            ->get()->map(fn ($s) => $s->start_time->format('H:i'))->all();
    }

    public function test_daily_break_leaves_its_hours_out(): void
    {
        $event = $this->makeRentalEvent([
            'rental_opening_hours' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '10:00', 'close' => '18:00', 'break_from' => '13:00', 'break_to' => '14:00']),
        ]);

        $this->assertSame(['10:00', '11:00', '12:00', '14:00', '15:00', '16:00', '17:00'], $this->startsOn($event, today()->format('Y-m-d')));
    }

    public function test_break_skips_any_slot_it_touches(): void
    {
        $event = $this->makeRentalEvent([
            'rental_slot_minutes' => 90,
            'rental_durations' => [90],
            'rental_opening_hours' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '10:00', 'close' => '17:00', 'break_from' => '13:00', 'break_to' => '13:30']),
        ]);

        // 13:00 would overlap the break, so the grid restarts when it ends; 16:30 would run past closing.
        $this->assertSame(['10:00', '11:30', '13:30', '15:00'], $this->startsOn($event, today()->format('Y-m-d')));
    }

    public function test_break_after_midnight_on_an_overnight_day(): void
    {
        $event = $this->makeRentalEvent([
            'rental_opening_hours' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '20:00', 'close' => '02:00', 'break_from' => '00:00', 'break_to' => '01:00']),
        ]);

        $this->assertSame(['20:00', '21:00', '22:00', '23:00', '01:00'], $this->startsOn($event, today()->format('Y-m-d')));
    }

    public function test_adding_a_break_later_removes_free_slots_and_keeps_booked_ones(): void
    {
        $event = $this->makeRentalEvent();
        $date = today()->addDay()->format('Y-m-d');
        $booked = $this->rentalSlot($event, $date, '18:00');
        $this->rentalBooking($event, [$booked]);

        $event->update(['rental_opening_hours' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '16:00', 'close' => '22:00', 'break_from' => '18:00', 'break_to' => '20:00'])]);

        $this->assertFalse($booked->fresh()->is_active);
        $this->assertFalse($event->timeSlots()->where('date', $date)->where('start_time', '19:00:00')->exists());
    }
}
