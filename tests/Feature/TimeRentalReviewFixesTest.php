<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Livewire\EventBooking;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\User;
use App\Services\SeatAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Findings of the whole-branch review, each pinned by a test.
class TimeRentalReviewFixesTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutVite();
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(9, 0));
        $this->event = $this->makeRentalEvent();
        $this->date = today()->addDay()->format('Y-m-d');
    }

    // MySQL REPEATABLE READ: a plain read before the slot lock would freeze an old snapshot.
    public function test_rental_pricing_locks_the_slots_before_any_other_read(): void
    {
        $ids = [$this->rentalSlot($this->event, $this->date, '16:00')->id];

        DB::transaction(function () use ($ids) {
            DB::enableQueryLog();
            app(SeatAllocationService::class)->lockAndPriceRental($this->event->id, $ids);
            $first = DB::getQueryLog()[0]['query'];
            DB::disableQueryLog();

            $this->assertStringContainsString('"time_slots"', $first);
        });
    }

    public function test_new_grid_never_overlaps_a_booked_slot(): void
    {
        $this->rentalBooking($this->event, [$this->rentalSlot($this->event, $this->date, '18:00')]);

        $this->event->update(['rental_slot_minutes' => 30, 'rental_durations' => [60]]);

        $overlapping = $this->event->timeSlots()->where('date', $this->date)->where('is_active', true)
            ->where('start_time', '<', '19:00:00')->where('end_time', '>', '18:00:00')->count();
        $this->assertSame(0, $overlapping);
        $this->assertTrue($this->event->timeSlots()->where('date', $this->date)->where('start_time', '17:30:00')->exists());
    }

    public function test_a_deletable_rental_booking_can_be_deleted(): void
    {
        $booking = $this->rentalBooking($this->event, [$this->rentalSlot($this->event, $this->date, '18:00')], ['status' => 'cancelled']);

        $booking->delete();

        $this->assertDatabaseMissing('booking_time_slots', ['booking_id' => $booking->id]);
    }

    public function test_zero_deposit_falls_back_to_paying_online_in_full(): void
    {
        $this->event->update(['rental_deposit_type' => 'fixed', 'rental_deposit_value' => 0]);

        $this->assertSame(30.0, $this->event->rentalDepositFor(30));
    }

    public function test_zero_deposit_is_rejected_on_the_form(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));

        Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
            ->fillForm(['rental_deposit_value' => 0])
            ->call('save')
            ->assertHasFormErrors(['rental_deposit_value']);
    }

    public function test_overnight_close_after_six_is_rejected_on_the_form(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));

        Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
            ->fillForm(['rental_opening_hours' => ['0' => ['open' => '16:00', 'close' => '07:00']]])
            ->call('save')
            ->assertHasFormErrors(['rental_opening_hours.0.close']);
    }

    public function test_extras_under_a_foreign_key_cannot_underprice_the_booking(): void
    {
        BookingSetting::set('thawani.secret_key', 'sk_test');
        BookingSetting::set('thawani.publishable_key', 'pk_test');
        BookingSetting::set('enabled_gateways', json_encode(['thawani']));
        Http::fake(['*checkout/session' => Http::response(['success' => true, 'data' => ['session_id' => 'S']])]);
        $ball = ExtraService::create(['event_id' => $this->event->id, 'name' => ['en' => 'Ball', 'ar' => 'كرة'], 'price' => 2, 'is_active' => true, 'quantity_available' => 50]);
        $typeId = $this->event->rentalTicketType()->id;

        Livewire::test(EventBooking::class, ['event' => $this->event])
            ->set('rentalDuration', 60)
            ->call('selectDate', $this->date)
            ->call('selectSlot', $this->rentalSlot($this->event, $this->date, '16:00')->id)
            ->set('ticketTypeServices', [$typeId => [$ball->id => 5], 999 => [$ball->id => 1]])
            ->call('nextStep')
            ->set('attendees.0.first_name', 'Sara')->set('attendees.0.last_name', 'Ali')->set('attendees.0.phone', '+96899999999')
            ->call('goToPaymentStep')->call('submitBooking');

        $booking = Booking::sole();
        $this->assertSame(5, (int) $booking->extraServices->first()->pivot->quantity);
        $this->assertSame(10.0, (float) $booking->services_price);
    }
}
