<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Filament\Resources\TimeSlotResource\Pages\EditTimeSlot;
use App\Filament\Resources\TimeSlotResource\Pages\ListTimeSlots;
use App\Livewire\EventBooking;
use App\Livewire\Kiosk\KioskBooking;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Kiosk;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

// Events sold per day: the admin sets dates + a daily capacity, the system keeps one
// all-day slot per date, and customers never see the time step.
class DatesOnlyEventTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setTime(15, 0));
        $this->event = $this->makeEvent(['dates_only' => true, 'daily_capacity' => 5]);
    }

    private function makeEvent(array $attributes = []): Event
    {
        $event = Event::create(array_merge([
            'title' => ['en' => 'Expo', 'ar' => 'معرض'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'expo-'.uniqid(),
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'منظم'],
            'start_date' => today()->format('Y-m-d'),
            'end_date' => today()->addDays(2)->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 1000,
        ], $attributes));

        TicketType::create([
            'event_id' => $event->id,
            'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 2,
            'quantity_available' => 100,
            'is_active' => true,
        ]);

        return $event;
    }

    private function slotOn(int $days): ?TimeSlot
    {
        return $this->event->timeSlots()->where('date', today()->addDays($days)->format('Y-m-d'))->first();
    }

    private function timedSlot(Event $event): TimeSlot
    {
        return TimeSlot::create([
            'event_id' => $event->id,
            'date' => today()->addDay()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '11:00',
            'max_attendees' => 50,
            'is_active' => true,
        ]);
    }

    private function book(TimeSlot $slot, int $quantity = 1): Booking
    {
        return Booking::create([
            'event_id' => $slot->event_id,
            'time_slot_id' => $slot->id,
            'ticket_type_id' => TicketType::where('event_id', $slot->event_id)->value('id'),
            'event_date' => $slot->date,
            'quantity' => $quantity,
            'ticket_price' => 2,
            'services_price' => 0,
            'total_price' => 2,
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
    }

    public function test_saving_the_event_keeps_one_all_day_slot_per_date(): void
    {
        $this->assertSame(3, $this->event->timeSlots()->where('is_all_day', true)->where('max_attendees', 5)->count());

        $this->event->update(['end_date' => today()->addDays(4)->format('Y-m-d')]);
        $this->assertSame(5, $this->event->timeSlots()->count());

        // A shorter event drops the empty days but never one that has bookings.
        $this->book($this->slotOn(4));
        $this->event->update(['end_date' => today()->addDay()->format('Y-m-d')]);
        $this->assertNull($this->slotOn(3));
        $this->assertNotNull($this->slotOn(4));
        $this->assertNotContains(today()->addDays(4)->format('Y-m-d'), $this->event->getBookableDates());
    }

    public function test_capacity_change_keeps_days_the_admin_customised_or_closed(): void
    {
        $this->slotOn(1)->update(['max_attendees' => 20]);
        $this->slotOn(2)->update(['is_active' => false]);

        $this->event->update(['daily_capacity' => 8]);

        $this->assertSame(8, (int) $this->slotOn(0)->max_attendees);
        $this->assertSame(20, (int) $this->slotOn(1)->max_attendees);
        $this->assertFalse($this->slotOn(2)->is_active);
    }

    public function test_web_flow_skips_the_time_step_both_ways(): void
    {
        Livewire::test(EventBooking::class, ['event' => $this->event])
            ->assertDontSee(__('event_booking.steps.time'))
            ->call('selectDate', today()->addDay()->format('Y-m-d'))
            ->assertSet('step', 3)
            ->assertSet('selectedSlot', $this->slotOn(1)->id)
            ->call('previousStep')
            ->assertSet('step', 1);
    }

    public function test_full_day_is_refused(): void
    {
        $this->book($this->slotOn(1), 5);

        Livewire::test(EventBooking::class, ['event' => $this->event])
            ->call('selectDate', today()->addDay()->format('Y-m-d'))
            ->assertSet('step', 1)
            ->assertSet('selectedSlot', null);
    }

    public function test_today_sells_until_midnight_minus_the_cutoff(): void
    {
        $today = today()->format('Y-m-d');
        $this->assertContains($today, $this->event->getBookableDates());

        $this->event->update(['booking_cutoff_enabled' => true, 'booking_cutoff_value' => 6, 'booking_cutoff_unit' => 'hours']);

        $this->travelTo(today()->setTime(17, 59));
        $this->assertContains($today, $this->event->getBookableDates());

        $this->travelTo(today()->setTime(18, 0));
        $this->assertNotContains($today, $this->event->getBookableDates());
    }

    public function test_kiosk_lands_on_tickets_and_turns_away_when_today_is_not_sold_there(): void
    {
        $kiosk = Kiosk::create([
            'name' => 'K', 'code' => 'k', 'event_id' => $this->event->id, 'is_active' => true,
            'idle_timeout_seconds' => 90, 'enabled_payment_methods' => ['pay_at_counter'], 'reader_connected' => true,
        ]);

        Livewire::test(KioskBooking::class, ['kiosk' => $kiosk])
            ->assertSet('step', 3)
            ->assertSet('selectedSlot', $this->slotOn(0)->id);

        $this->slotOn(0)->update(['booking_channel' => 'online']);

        Livewire::test(KioskBooking::class, ['kiosk' => $kiosk])
            ->assertSet('step', 1)
            ->assertSet('noAvailabilityToday', true);
    }

    public function test_switching_mode_swaps_which_slots_are_sold(): void
    {
        $event = $this->makeEvent();
        $timed = $this->timedSlot($event);
        $timed->update(['start_time' => '00:00', 'end_time' => '00:00']);
        $this->assertTrue($timed->fresh()->isAvailable());

        $event->update(['dates_only' => true, 'daily_capacity' => 5]);
        $this->assertFalse($timed->fresh()->isAvailable());
        $this->assertCount(3, $event->getBookableDates());
        $this->assertSame(3, TimeSlot::where('event_id', $event->id)->sellable()->count());

        $event->update(['dates_only' => false]);
        $this->assertTrue($timed->fresh()->isAvailable());
        $this->assertCount(1, $event->getBookableDates());
        $this->assertSame([$timed->id], TimeSlot::where('event_id', $event->id)->sellable()->pluck('id')->all());
    }

    public function test_admin_can_switch_mode_only_without_upcoming_bookings(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $event = $this->makeEvent();
        $timed = $this->timedSlot($event);

        Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->fillForm(['dates_only' => true, 'daily_capacity' => null])
            ->call('save')
            ->assertHasFormErrors(['daily_capacity' => 'required'])
            ->fillForm(['daily_capacity' => 7])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(3, $event->timeSlots()->where('is_all_day', true)->where('max_attendees', 7)->count());

        $event->fresh()->update(['dates_only' => false]);
        $this->book($timed);

        Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->assertFormFieldIsDisabled('dates_only');
    }

    public function test_admin_can_adjust_one_day_without_touching_its_date_or_time(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $slot = $this->slotOn(1);

        Livewire::test(ListTimeSlots::class)->call('loadTable')->assertSee(__('time_slot.all_day'));

        Livewire::test(EditTimeSlot::class, ['record' => $slot->getRouteKey()])
            ->assertFormFieldIsDisabled('date')
            ->assertFormFieldIsHidden('start_time')
            ->fillForm(['max_attendees' => 30])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(30, (int) $slot->fresh()->max_attendees);
        $this->assertTrue($slot->fresh()->date->equalTo($slot->date));
    }

    public function test_time_label_follows_the_requested_language(): void
    {
        $this->assertSame('All day', $this->slotOn(0)->getTimeRange('en'));
        $this->assertSame('طوال اليوم', $this->slotOn(0)->getTimeRange('ar'));
    }
}
