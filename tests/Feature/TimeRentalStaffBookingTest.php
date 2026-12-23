<?php

namespace Tests\Feature;

use App\Filament\Pages\BookingWizard;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\User;
use App\Services\StaffBookingService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Staff (admin wizard) and integrations (admin API) book fields too.
class TimeRentalStaffBookingTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private string $date;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(9, 0));
        $this->event = $this->makeRentalEvent();
        $this->event->rentalPriceRules()->create(['days_of_week' => null, 'start_time' => '17:00', 'end_time' => '22:00', 'price_per_hour' => 20]);
        $this->date = today()->addDay()->format('Y-m-d');

        $role = Role::findOrCreate('super_admin', 'web');
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $ability) {
            $role->givePermissionTo(Permission::findOrCreate("{$ability}:Booking", 'web'));
        }
        $role->givePermissionTo(Permission::findOrCreate('View:BookingWizard', 'web'));
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole($role);
    }

    private function slotId(string $start, ?Event $event = null): int
    {
        return $this->rentalSlot($event ?? $this->event, $this->date, $start)->id;
    }

    private function booker(): array
    {
        return ['first_name' => 'Sara', 'last_name' => 'Ali', 'phone' => '+96899999999'];
    }

    public function test_staff_creates_rental_with_partial_cash_payment(): void
    {
        $this->actingAs($this->admin);

        $booking = app(StaffBookingService::class)->createRental(
            ['event_id' => $this->event->id, 'event_date' => $this->date, 'time_slot_ids' => [$this->slotId('16:00'), $this->slotId('17:00')]],
            $this->booker(),
            ['payment_method' => 'cash', 'amount' => 10],
        );

        $this->assertSame(Booking::STATUS_CONFIRMED, $booking->status);
        $this->assertSame(35.0, (float) $booking->total_price);
        $this->assertSame('partial', $booking->fresh()->payment_status);
        $this->assertSame(25.0, $booking->fresh()->balance_due);
        $this->assertSame(2, $booking->timeSlots()->count());
        $this->assertSame('admin', $booking->source);
    }

    public function test_slot_date_must_match_event_date(): void
    {
        $this->expectException(\Exception::class);

        app(StaffBookingService::class)->createRental(
            ['event_id' => $this->event->id, 'event_date' => today()->addDays(2)->format('Y-m-d'), 'time_slot_ids' => [$this->slotId('16:00')]],
            $this->booker(),
        );
    }

    private function api(array $overrides = [])
    {
        Sanctum::actingAs($this->admin);

        return $this->postJson('/api/admin/bookings', array_merge([
            'event_id' => $this->event->id,
            'time_slot_ids' => [$this->slotId('16:00'), $this->slotId('17:00')],
            'event_date' => $this->date,
            'attendees' => [$this->booker() + ['ticket_type_id' => 0]],
            'payment' => ['method' => 'cash', 'amount' => 0],
        ], $overrides));
    }

    public function test_api_creates_rental_from_slot_ids(): void
    {
        $this->api(['total_price' => 0.1])->assertCreated();

        $booking = Booking::sole();
        $this->assertSame(35.0, (float) $booking->total_price);
        $this->assertSame([$this->slotId('16:00'), $this->slotId('17:00')], $booking->timeSlots->pluck('id')->all());
    }

    public function test_api_rejects_taken_or_non_contiguous_slots(): void
    {
        $this->api(['time_slot_ids' => [$this->slotId('16:00'), $this->slotId('18:00')]])->assertStatus(422);

        $this->rentalBooking($this->event, [$this->rentalSlot($this->event, $this->date, '17:00')]);
        $this->api()->assertStatus(422);

        $this->assertSame(1, Booking::count());
    }

    public function test_api_rejects_slot_ids_from_another_event(): void
    {
        $other = $this->makeRentalEvent();

        $this->api(['time_slot_ids' => [$this->slotId('16:00'), $this->slotId('17:00', $other)]])->assertStatus(422);
        $this->assertSame(0, Booking::count());
    }

    public function test_api_rental_needs_exactly_one_booker(): void
    {
        $this->api(['attendees' => [$this->booker() + ['ticket_type_id' => 0], $this->booker() + ['ticket_type_id' => 0]]])->assertStatus(422);
    }

    public function test_api_rental_reschedule_returns_422(): void
    {
        $booking = $this->rentalBooking($this->event, [$this->rentalSlot($this->event, $this->date, '16:00')]);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/admin/bookings/{$booking->id}", ['time_slot_id' => $this->slotId('20:00')])->assertStatus(422);
    }

    public function test_user_without_create_booking_permission_gets_403(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_active' => true]));

        $this->postJson('/api/admin/bookings', [])->assertForbidden();
    }

    public function test_admin_wizard_books_a_two_hour_rental(): void
    {
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $typeId = $this->event->rentalTicketType()->id;

        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set('data.event_date', $this->date)
            ->set('data.time_slot_id', $this->slotId('17:00'))
            ->set('data.rental_duration', 120)
            ->assertSet('data.total_price', '40.000')
            ->set('data.attendees', [$typeId => [$this->booker() + ['ticket_type_id' => $typeId, 'email' => 'sara@example.com']]])
            ->set('data.payment_method', 'cash')
            ->set('data.payment_amount', '12')
            ->call('createBooking');

        $booking = Booking::sole();
        $this->assertSame([$this->slotId('17:00'), $this->slotId('18:00')], $booking->timeSlots->pluck('id')->all());
        $this->assertSame(40.0, (float) $booking->total_price);
        $this->assertSame('partial', $booking->payment_status);
    }
}
