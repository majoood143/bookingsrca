<?php

namespace Tests\Feature;

use App\Filament\Pages\BookingWizard;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Filament\Resources\ExtraServiceResource\Pages\EditExtraService;
use App\Filament\Resources\TicketTypeResource\Pages\EditTicketType;
use App\Livewire\EventBooking;
use App\Livewire\Kiosk\KioskBooking;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\Kiosk;
use App\Models\TicketType;
use App\Models\User;
use App\Services\StaffBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

// A ticket type can be sold for some kinds of day only, so a females day has its own price.
class DayPricingTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private TicketType $normal;

    private TicketType $females;

    private string $today;

    private string $tomorrow;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        BookingSetting::clearCache();
        app()->setLocale('en');
        session(['locale' => 'en']);
        $this->travelTo(now()->setTime(15, 0));
        $this->today = today()->format('Y-m-d');
        $this->tomorrow = today()->addDay()->format('Y-m-d');

        $this->event = Event::create([
            'title' => ['en' => 'Expo', 'ar' => 'معرض'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'expo',
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'منظم'],
            'start_date' => $this->today,
            'end_date' => today()->addDays(3)->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 1000,
            'dates_only' => true,
            'daily_capacity' => 5,
            'special_days' => [['type' => 'females', 'dates' => [$this->tomorrow]]],
        ]);
        $this->normal = $this->type('Regular pass', 5, ['normal']);
        $this->females = $this->type('Ladies pass', 3, ['females']);
    }

    private function type(string $name, float $price, ?array $days): TicketType
    {
        return TicketType::create([
            'event_id' => $this->event->id,
            'name' => ['en' => $name, 'ar' => $name],
            'description' => ['en' => '', 'ar' => ''],
            'price' => $price,
            'quantity_available' => 100,
            'is_active' => true,
            'day_types' => $days,
        ]);
    }

    private function sell(TicketType $type, string $date): Booking
    {
        return app(StaffBookingService::class)->create([
            'event_id' => $this->event->id,
            'time_slot_id' => $this->event->timeSlots()->where('date', $date)->value('id'),
            'event_date' => $date,
        ], [['ticket_type_id' => $type->id, 'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.com']], enforceCapacity: false);
    }

    public function test_customer_is_offered_only_the_tickets_of_the_chosen_day(): void
    {
        $page = Livewire::test(EventBooking::class, ['event' => $this->event])
            ->call('selectDate', $this->today)
            ->assertSee('Regular pass')->assertDontSee('Ladies pass')
            ->call('incrementQuantity', $this->normal->id)
            ->assertSet('totalPrice', 5)
            ->call('nextStep')
            ->assertSet('attendees.0.ticket_type_id', $this->normal->id)
            ->set('attendees.0.first_name', 'Sara');

        // Changing the day drops the other day's ticket and price; the details typed stay.
        $page->set('step', 1)
            ->call('selectDate', $this->tomorrow, true)
            ->assertSee('Ladies pass')->assertDontSee('Regular pass')
            ->assertSet('totalPrice', 0)
            ->call('incrementQuantity', $this->females->id)
            ->assertSet('totalPrice', 3)
            ->call('nextStep')
            ->assertSet('attendees.0.ticket_type_id', $this->females->id)
            ->assertSet('attendees.0.first_name', 'Sara');
    }

    public function test_a_ticket_without_days_is_sold_every_day(): void
    {
        $every = $this->type('Any day pass', 9, null);

        $this->assertEquals(9, $this->sell($every, $this->today)->total_price);
        $this->assertEquals(9, $this->sell($every, $this->tomorrow)->total_price);
    }

    public function test_the_wrong_days_ticket_is_refused_even_for_staff(): void
    {
        $this->assertEquals(3, $this->sell($this->females, $this->tomorrow)->total_price);

        foreach ([[$this->females, $this->today], [$this->normal, $this->tomorrow]] as [$type, $date]) {
            try {
                $this->sell($type, $date);
                $this->fail('Sold a ticket on a day it is not for.');
            } catch (\Exception $e) {
                $this->assertStringContainsString('is not sold for', $e->getMessage());
            }
        }

        $this->assertSame(1, Booking::count());
    }

    public function test_moving_a_booking_to_another_kind_of_day_keeps_the_price_paid(): void
    {
        $booking = $this->sell($this->normal, $this->today);
        $booking->reschedule($this->event->timeSlots()->where('date', $this->tomorrow)->value('id'));

        $this->assertSame($this->tomorrow, $booking->fresh()->event_date->format('Y-m-d'));
        $this->assertEquals(5, $booking->fresh()->total_price);
    }

    public function test_kiosk_sells_todays_tickets(): void
    {
        $this->event->update(['special_days' => [['type' => 'females', 'dates' => [$this->today]]]]);
        $kiosk = Kiosk::create([
            'name' => 'K', 'code' => 'k', 'event_id' => $this->event->id, 'is_active' => true,
            'idle_timeout_seconds' => 90, 'enabled_payment_methods' => ['pay_at_counter'], 'reader_connected' => true,
        ]);

        Livewire::test(KioskBooking::class, ['kiosk' => $kiosk])
            ->call('startBooking', 'en')
            ->assertSee('Ladies pass')->assertDontSee('Regular pass');
    }

    public function test_staff_wizard_follows_the_day(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));

        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set("data.ticket_quantities.{$this->normal->id}", 2)
            ->assertSee('Regular pass')->assertDontSee('Ladies pass')
            ->set('data.event_date', $this->tomorrow)
            ->assertSee('Ladies pass')->assertDontSee('Regular pass')
            ->assertSet("data.ticket_quantities.{$this->normal->id}", null);
    }

    public function test_staff_wizard_drops_the_other_days_service(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $any = $this->type('Any day pass', 9, null);
        $circus = $this->service('Circus show', 4, ['normal']);
        $parking = $this->service('Parking', 1, null);

        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set("data.ticket_quantities.{$any->id}", 1)
            ->set("data.attendees.{$any->id}.0.extra_service_ids", [$circus->id, $parking->id])
            ->set('data.event_date', $this->tomorrow)
            ->assertSet("data.attendees.{$any->id}.0.extra_service_ids", [$parking->id])
            ->assertSet('data.total_price', '10.000');
    }

    public function test_admin_links_a_ticket_to_a_custom_day_that_can_be_renamed(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $day = ['type' => 'custom', 'dates' => [$this->tomorrow], 'name' => ['en' => 'Students', 'ar' => 'طلاب']];
        $this->event->update(['special_days' => [$day]]);
        $key = $this->event->specialDay($this->tomorrow)['key'];

        $edit = fn () => Livewire::test(EditTicketType::class, ['record' => $this->females->getRouteKey()]);
        $edit()->set('data.day_types', ['kids'])->call('save')->assertHasErrors();
        $edit()->set('data.day_types', [$key])->call('save')->assertHasNoFormErrors();
        $this->assertSame([$key], $this->females->fresh()->day_types);

        // The event form keeps the day's id, so the ticket still finds it under its new name.
        $form = Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()]);
        $row = array_key_first($form->get('data.special_days'));
        $form->set("data.special_days.{$row}.name.en", 'University')->call('save')->assertHasNoFormErrors();

        $event = $this->event->fresh();
        $this->assertSame('University', $event->specialDay($this->tomorrow, 'en')['label']);
        $this->assertTrue($event->sellsOn($this->females->fresh(), $this->tomorrow));
        $this->assertFalse($event->sellsOn($this->females->fresh(), $this->today));
    }

    private function service(string $name, float $price, ?array $days): ExtraService
    {
        return ExtraService::create([
            'event_id' => $this->event->id, 'name' => ['en' => $name, 'ar' => $name], 'price' => $price,
            'is_active' => true, 'day_types' => $days,
        ]);
    }

    private function details(Testable $page): Testable
    {
        foreach (['first_name' => 'Sara', 'last_name' => 'Ali', 'email' => 's@example.com', 'phone' => '91234567', 'gender' => 'female', 'identity_number' => '1'] as $field => $value) {
            $page->set("attendees.0.{$field}", $value);
        }

        return $page;
    }

    public function test_customer_is_offered_only_the_services_of_the_chosen_day(): void
    {
        BookingSetting::set('enabled_gateways', json_encode(['cash']));
        $circus = $this->service('Circus show', 4, ['normal']);
        $henna = $this->service('Henna corner', 2, ['females']);

        $page = Livewire::test(EventBooking::class, ['event' => $this->event])
            ->call('selectDate', $this->today)
            ->call('incrementQuantity', $this->normal->id)
            ->call('nextStep')
            ->assertSee('Circus show')->assertDontSee('Henna corner')
            ->call('incrementServiceQty', $this->normal->id, $circus->id)
            ->assertSet('totalPrice', 9);

        // The females ticket and its service, at their own prices, all the way to the booking.
        $page->set('step', 1)
            ->call('selectDate', $this->tomorrow, true)
            ->assertSet('totalPrice', 0)
            ->call('incrementQuantity', $this->females->id)
            ->call('nextStep')
            ->assertSee('Henna corner')->assertDontSee('Circus show')
            ->call('incrementServiceQty', $this->females->id, $henna->id)
            ->assertSet('totalPrice', 5)
            ->call('nextStep');
        $this->details($page)->set('agreedToTerms', true)->call('submitBooking')->assertHasNoErrors();

        $this->assertEquals(5, Booking::sole()->total_price);
        $this->assertSame([$henna->id], Booking::sole()->extraServices->modelKeys());
    }

    public function test_a_service_every_ticket_can_buy_survives_a_change_of_day(): void
    {
        $any = $this->type('Any day pass', 9, null);
        $parking = $this->service('Parking', 1, null);

        Livewire::test(EventBooking::class, ['event' => $this->event])
            ->call('selectDate', $this->today)
            ->call('incrementQuantity', $any->id)
            ->call('nextStep')
            ->call('incrementServiceQty', $any->id, $parking->id)
            ->set('step', 1)
            ->call('selectDate', $this->tomorrow, true)
            ->assertSet('totalPrice', 10);
    }

    public function test_the_wrong_days_service_is_refused_even_for_staff(): void
    {
        $henna = $this->service('Henna corner', 2, ['females']);
        $this->expectExceptionMessage('Henna corner is not sold for');

        app(StaffBookingService::class)->create([
            'event_id' => $this->event->id,
            'time_slot_id' => $this->event->timeSlots()->where('date', $this->today)->value('id'),
            'event_date' => $this->today,
        ], [['ticket_type_id' => $this->normal->id, 'first_name' => 'A', 'last_name' => 'B', 'extra_service_ids' => [$henna->id]]], enforceCapacity: false);
    }

    public function test_the_browser_cannot_swap_a_paid_ticket_for_a_dearer_one(): void
    {
        BookingSetting::set('enabled_gateways', json_encode(['cash']));
        $vip = $this->type('VIP pass', 50, null);

        $page = Livewire::test(EventBooking::class, ['event' => $this->event])
            ->call('selectDate', $this->today)
            ->call('incrementQuantity', $this->normal->id)
            ->call('nextStep');
        $this->details($page)->set('agreedToTerms', true)
            ->set('attendees.0.ticket_type_id', $vip->id)
            ->call('submitBooking');
        $this->assertSame(0, Booking::count());

        $page->set('attendees.0.ticket_type_id', $this->normal->id)->call('submitBooking');
        $this->assertSame(1, Booking::count());
    }

    public function test_admin_is_warned_about_a_day_with_no_ticket(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $save = fn () => Livewire::test(EditTicketType::class, ['record' => $this->normal->getRouteKey()])->call('save');

        $this->assertSame([], $this->event->dayTypesWithoutTickets());
        $save()->assertNotNotified(__('event.day_types.no_ticket'));

        $this->females->update(['is_active' => false]);
        $this->assertSame(['Females only'], $this->event->dayTypesWithoutTickets());
        $save()->assertNotified();
    }

    public function test_admin_sets_a_services_days(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $henna = $this->service('Henna corner', 2, null);

        Livewire::test(EditExtraService::class, ['record' => $henna->getRouteKey()])
            ->set('data.day_types', ['females'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['females'], $henna->fresh()->day_types);
    }

    public function test_staff_moving_a_booking_see_who_the_day_is_for_and_that_the_price_differs(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $booking = $this->sell($this->normal, $this->today);

        Livewire::test(ListBookings::class)
            ->mountTableAction('reschedule', $booking)
            ->assertMountedActionModalDontSee(__('booking.reschedule.other_price'))
            ->setTableActionData(['event_date' => $this->tomorrow])
            ->assertMountedActionModalSee('Females only')
            ->assertMountedActionModalSee(__('booking.reschedule.other_price'));
    }
}
