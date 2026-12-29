<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource;
use App\Filament\Resources\EventResource\Pages\CreateEvent;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Admins set up a court on the event form: type, hours, durations, prices, deposit.
class TimeRentalEventFormTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        BookingSetting::clearCache();
        BookingSetting::set('booking_type_time_rental_enabled', 'true');
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->travelTo(today()->setTime(9, 0));
        $this->event = $this->makeRentalEvent(['booking_type' => Event::BOOKING_TYPE_TICKETS]);
    }

    private function edit()
    {
        return Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()]);
    }

    private function rentalForm(array $overrides = []): array
    {
        $hours = [];
        foreach (range(0, 6) as $d) {
            $hours[(string) $d] = ['open' => '16:00', 'close' => '24:00'];
        }

        return array_merge([
            'booking_type' => Event::BOOKING_TYPE_TIME_RENTAL,
            'rental_slot_minutes' => 60,
            'rental_durations' => ['60', '120'],
            'rental_opening_hours' => $hours,
            'rental_base_price_per_hour' => 15,
            'rental_payment_mode' => Event::RENTAL_PAYMENT_DEPOSIT,
            'rental_deposit_type' => 'percent',
            'rental_deposit_value' => 30,
        ], $overrides);
    }

    public function test_admin_turns_an_event_into_a_court_and_slots_are_generated(): void
    {
        $this->edit()->fillForm($this->rentalForm())->call('save')->assertHasNoFormErrors();

        $event = $this->event->fresh();
        $this->assertTrue($event->isTimeRental());
        $this->assertSame([60, 120], array_map('intval', $event->rental_durations));
        $this->assertSame(8, $event->timeSlots()->where('date', today()->format('Y-m-d'))->count());
    }

    public function test_price_rules_are_saved_from_the_form(): void
    {
        $this->edit()->fillForm($this->rentalForm())
            ->set('data.rentalPriceRules', [
                ['days_of_week' => [], 'start_time' => '17:00', 'end_time' => '24:00', 'price_per_hour' => 20],
            ])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(20.0, $this->event->fresh()->rentalSlotPrice($this->rentalSlot($this->event, today()->format('Y-m-d'), '18:00')));
    }

    public function test_overlapping_price_rules_are_rejected(): void
    {
        $this->edit()->fillForm($this->rentalForm())
            ->set('data.rentalPriceRules', [
                ['days_of_week' => [], 'start_time' => '17:00', 'end_time' => '21:00', 'price_per_hour' => 20],
                ['days_of_week' => [], 'start_time' => '20:00', 'end_time' => '23:00', 'price_per_hour' => 25],
            ])
            ->call('save')
            ->assertHasFormErrors(['rentalPriceRules']);
    }

    public function test_rule_end_must_differ_from_start(): void
    {
        $this->edit()->fillForm($this->rentalForm())
            ->set('data.rentalPriceRules', [['days_of_week' => [], 'start_time' => '21:00', 'end_time' => '21:00', 'price_per_hour' => 20]])
            ->call('save')
            ->assertHasFormErrors(['rentalPriceRules']);
    }

    public function test_duration_not_multiple_of_slot_length_is_rejected(): void
    {
        $this->edit()->fillForm($this->rentalForm(['rental_durations' => ['90']]))
            ->call('save')
            ->assertHasFormErrors(['rental_durations']);
    }

    public function test_new_event_starts_from_the_rental_defaults_in_settings(): void
    {
        Livewire::test(CreateEvent::class)
            ->assertFormSet(['rental_deposit_value' => 30, 'rental_slot_minutes' => 60, 'rental_payment_mode' => Event::RENTAL_PAYMENT_DEPOSIT]);
    }

    public function test_disabled_type_is_hidden_on_create_but_kept_on_existing_event(): void
    {
        BookingSetting::set('booking_type_time_rental_enabled', 'false');

        $this->assertArrayNotHasKey(Event::BOOKING_TYPE_TIME_RENTAL, EventResource::bookingTypeOptions(null));
        $court = $this->makeRentalEvent();
        $this->assertArrayHasKey(Event::BOOKING_TYPE_TIME_RENTAL, EventResource::bookingTypeOptions($court));
    }

    public function test_a_court_must_be_open_at_least_one_day(): void
    {
        $closed = array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => null, 'close' => null]);

        $this->edit()->fillForm($this->rentalForm(['rental_opening_hours' => $closed]))
            ->call('save')
            ->assertHasFormErrors(['rental_opening_hours.0.open']);

        $closed['5'] = ['open' => '16:00', 'close' => '23:00'];
        $this->edit()->fillForm($this->rentalForm(['rental_opening_hours' => $closed]))
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_break_needs_both_times_and_is_saved(): void
    {
        $hours = $this->rentalForm()['rental_opening_hours'];
        $hours['1'] += ['break_from' => '18:00', 'break_to' => null];

        $this->edit()->fillForm($this->rentalForm(['rental_opening_hours' => $hours]))
            ->call('save')
            ->assertHasFormErrors(['rental_opening_hours.1.break_to']);

        $hours['1']['break_to'] = '19:00';
        $this->edit()->fillForm($this->rentalForm(['rental_opening_hours' => $hours]))
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('19:00', $this->event->fresh()->rental_opening_hours['1']['break_to']);
    }
}
