<?php

namespace Tests\Feature;

use App\Filament\Pages\BookingWizard;
use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\BookingResource\Pages\ViewBooking;
use App\Jobs\GenerateAttendeeTicketAssets;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\PromoCode;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\StaffBookingService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Phase 1 (AUDIT #28, #29, #16): staff and integration bookings go through the same
// pricing/stock engine as web and kiosk, and status changes only through Booking methods.
class StaffBookingTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private TimeSlot $slot;

    private TicketType $adult;

    private ExtraService $guide;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->event = $this->makeEvent('main-event');
        $this->slot = TimeSlot::create([
            'event_id' => $this->event->id,
            'date' => now()->addDay()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '11:00',
            'max_attendees' => 2,
            'is_active' => true,
        ]);
        $this->adult = $this->makeTicketType($this->event, 15);
        $this->guide = ExtraService::create([
            'event_id' => $this->event->id,
            'name' => ['en' => 'Guide', 'ar' => 'مرشد'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 4,
            'quantity_available' => 50,
            'is_active' => true,
        ]);

        $role = Role::findOrCreate('super_admin', 'web');
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'Refund'] as $ability) {
            $role->givePermissionTo(Permission::findOrCreate("{$ability}:Booking", 'web'));
        }
        $role->givePermissionTo(Permission::findOrCreate('View:BookingWizard', 'web'));
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole($role);
    }

    private function makeEvent(string $slug): Event
    {
        return Event::create([
            'title' => ['en' => 'Event', 'ar' => 'فعالية'],
            'description' => ['en' => 'd', 'ar' => 'و'],
            'slug' => $slug,
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => 'Org',
            'start_date' => now()->addDay()->format('Y-m-d'),
            'end_date' => now()->addMonth()->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
        ]);
    }

    private function makeTicketType(Event $event, float $price): TicketType
    {
        return TicketType::create([
            'event_id' => $event->id,
            'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => $price,
            'quantity_available' => 100,
            'is_active' => true,
        ]);
    }

    private function attendee(int $ticketTypeId, array $extra = []): array
    {
        return array_merge(['ticket_type_id' => $ticketTypeId, 'first_name' => 'Sara', 'last_name' => 'Ali', 'email' => 'sara@example.com', 'phone' => '+96890000000', 'nationality' => 'OM'], $extra);
    }

    // ── Admin wizard ────────────────────────────────────────────────────────

    public function test_wizard_prices_from_the_database_not_from_the_form(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set('data.event_date', $this->slot->date->format('Y-m-d'))
            ->set('data.time_slot_id', $this->slot->id)
            ->set("data.ticket_quantities.{$this->adult->id}", 1)
            ->set('data.attendees', [$this->adult->id => [
                $this->attendee($this->adult->id, ['ticket_price' => '0.100', 'extra_service_ids' => [$this->guide->id]]),
            ]])
            // A tampered form state: totals the browser could send.
            ->set('data.ticket_price', '0.100')
            ->set('data.total_price', '0.100')
            ->set('data.payment_method', 'cash')
            ->set('data.payment_amount', '19')
            ->set('data.payment_reference', 'R-1')
            ->call('createBooking')
            ->assertHasNoFormErrors();

        $booking = Booking::sole();
        $this->assertSame('confirmed', $booking->status);
        $this->assertEquals(15, $booking->ticket_price);
        $this->assertEquals(4, $booking->services_price);
        $this->assertEquals(19, $booking->total_price);
        $this->assertEquals(15, $booking->attendees->sole()->ticket_price);
        $this->assertSame('admin', $booking->source);
        $this->assertSame(19.0, $booking->total_paid);
    }

    public function test_wizard_rejects_a_ticket_type_from_another_event(): void
    {
        $this->actingAs($this->admin);
        $cheap = $this->makeTicketType($this->makeEvent('other-event'), 1);

        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set('data.event_date', $this->slot->date->format('Y-m-d'))
            ->set('data.time_slot_id', $this->slot->id)
            ->set("data.ticket_quantities.{$cheap->id}", 1)
            ->set('data.attendees', [$cheap->id => [$this->attendee($cheap->id)]])
            ->set('data.payment_method', 'cash')
            ->set('data.payment_reference', 'R-1')
            ->call('createBooking')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame(0, Booking::count());
    }

    private function wizardWithExtraSlots(array $extraSlotIds)
    {
        $this->actingAs($this->admin);

        return Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set('data.event_date', $this->slot->date->format('Y-m-d'))
            ->set('data.time_slot_id', $this->slot->id)
            ->set("data.ticket_quantities.{$this->adult->id}", 1)
            ->set('data.attendees', [$this->adult->id => [
                $this->attendee($this->adult->id, ['ticket_price' => '15', 'extra_service_ids' => [$this->guide->id]]),
            ]])
            ->set('data.extra_time_slot_ids', $extraSlotIds)
            ->set('data.payment_method', 'cash')
            ->set('data.payment_reference', 'R-1');
    }

    public function test_wizard_books_several_slots_for_the_same_customer(): void
    {
        $later = $this->slot($this->event, '15:00');

        $wizard = $this->wizardWithExtraSlots([$later->id])
            ->assertSet('data.total_price', '38.000')
            ->assertSet('data.payment_amount', '38.000')
            ->set('data.payment_amount', '25')
            ->call('createBooking')
            ->assertHasNoFormErrors();

        $bookings = Booking::orderBy('event_date')->get();
        $this->assertSame([$this->slot->id, $later->id], $bookings->pluck('time_slot_id')->all());
        $this->assertSame(['confirmed', 'confirmed'], $bookings->pluck('status')->all());
        $this->assertSame([19.0, 6.0], $bookings->map->total_paid->all());
        $this->assertSame(['paid', 'partial'], $bookings->pluck('payment_status')->all());
        $this->assertSame(['Sara', 'Sara'], $bookings->map(fn ($b) => $b->attendees->sole()->first_name)->all());
        $this->assertSame(1, $later->fresh()->current_bookings);
        $this->assertSame(2, $this->adult->fresh()->quantity_sold);

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $wizard->call('$refresh')
                ->assertSee($bookings[0]->booking_reference)
                ->assertSee($bookings[1]->booking_reference)
                ->assertSee(__('booking.wizard.all_slots_total', ['count' => 2]));
        }

        $wizard->call('startNewBooking')->assertSet('createdBookings', null);
    }

    public function test_wizard_refuses_an_extra_slot_of_another_event_or_an_inactive_one(): void
    {
        $inactive = $this->slot($this->event, '15:00');
        $inactive->update(['is_active' => false]);

        foreach ([$this->slot($this->makeEvent('other-event'), '15:00'), $inactive] as $slot) {
            $this->wizardWithExtraSlots([$slot->id])->call('createBooking')->assertHasFormErrors();
        }

        $this->assertSame(0, Booking::count());
    }

    public function test_three_decimal_prices_survive_from_ticket_to_payment(): void
    {
        $this->adult->update(['price' => 2.503]);
        $this->guide->update(['price' => 1.255]);
        $slot = ['event_id' => $this->event->id, 'time_slot_id' => $this->slot->id, 'event_date' => $this->slot->date->format('Y-m-d')];
        $attendees = [$this->attendee($this->adult->id, ['extra_service_ids' => [$this->guide->id]])];
        $bookings = app(StaffBookingService::class);

        $paid = $bookings->create($slot, $attendees, ['amount' => '3.758'])->fresh();
        $this->assertSame('3.758', $paid->total_price);
        $this->assertSame('2.503', $paid->attendees->sole()->ticket_price);
        $this->assertSame('3.758', $paid->payments->sole()->amount);
        $this->assertSame('paid', $paid->payment_status);
        $this->assertEquals(0, $paid->balance_due);

        $short = $bookings->create($slot, $attendees, ['amount' => '3.755'])->fresh();
        $this->assertSame('partial', $short->payment_status);
        $this->assertSame(0.003, $short->balance_due);

        $this->assertSame(0.255, (new PromoCode(['discount_type' => 'percentage', 'discount_value' => 10]))->calculateDiscount(2.55));
    }

    public function test_booking_several_slots_is_all_or_nothing(): void
    {
        $full = $this->slot($this->event, '15:00', max: 0);
        $slots = array_map(fn ($slot) => ['event_id' => $this->event->id, 'time_slot_id' => $slot->id, 'event_date' => $slot->date->format('Y-m-d')], [$this->slot, $full]);

        try {
            app(StaffBookingService::class)->createForSlots($slots, [$this->attendee($this->adult->id)], ['amount' => 30]);
            $this->fail('Booked a full slot');
        } catch (\Exception) {
        }

        $this->assertSame(0, Booking::count());
        $this->assertSame(0, (int) $this->slot->fresh()->current_bookings);
    }

    // The UI path: the + button builds the attendee rows, staff type into them.
    private function wizardWithTwoAdults()
    {
        $this->actingAs($this->admin);
        $a = $this->adult->id;
        $plus = TestAction::make("increase_{$a}")->schemaComponent("ticket_quantities.{$a}", 'form');

        return Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set('data.event_date', $this->slot->date->format('Y-m-d'))
            ->set('data.time_slot_id', $this->slot->id)
            ->callAction($plus)
            ->callAction($plus)
            ->set("data.attendees.{$a}.0.first_name", 'Sara')
            ->set("data.attendees.{$a}.0.last_name", 'Ali');
    }

    public function test_wizard_copies_the_main_name_to_every_attendee_and_saves(): void
    {
        $this->wizardWithTwoAdults()
            ->set('data.copy_contact_to_all', true)
            ->call('createBooking')
            ->assertHasNoFormErrors();

        $names = Booking::sole()->attendees->map(fn ($a) => "{$a->first_name} {$a->last_name}")->all();
        $this->assertSame(['Sara Ali', 'Sara Ali'], $names);
    }

    public function test_wizard_needs_no_payment_reference_and_defaults_every_nationality(): void
    {
        $wizard = $this->wizardWithTwoAdults()
            ->assertSet("data.attendees.{$this->adult->id}.1.nationality", 'OM')
            ->set("data.attendees.{$this->adult->id}.1.first_name", 'Omar')
            ->set("data.attendees.{$this->adult->id}.1.last_name", 'Said')
            ->call('createBooking')
            ->assertHasNoFormErrors();

        $this->assertNotNull($wizard->get('createdBookings'));
        $this->assertSame(['OM', 'OM'], Booking::sole()->attendees->pluck('nationality')->all());
    }

    public function test_amount_received_follows_the_total_after_a_manual_edit(): void
    {
        $this->actingAs($this->admin);
        $plus = TestAction::make("increase_{$this->adult->id}")->schemaComponent("ticket_quantities.{$this->adult->id}", 'form');

        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set('data.time_slot_id', $this->slot->id)
            ->callAction($plus)
            ->set('data.payment_amount', '5')
            ->callAction($plus)
            ->assertSet('data.total_price', '30.000')
            ->assertSet('data.payment_amount', '30.000');
    }

    public function test_wizard_offers_ended_slots_in_both_lists_and_never_twice(): void
    {
        $this->actingAs($this->admin);
        $ended = TimeSlot::create(['event_id' => $this->event->id, 'date' => now()->format('Y-m-d'), 'start_time' => '00:00', 'end_time' => '00:01', 'max_attendees' => 50, 'is_active' => true]);
        $past = __('booking.wizard.past_slot');

        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set('data.extra_time_slot_ids', [$this->slot->id, $ended->id])
            ->set('data.event_date', $this->slot->date->format('Y-m-d'))
            ->set('data.time_slot_id', $this->slot->id)
            ->assertSet('data.extra_time_slot_ids', [$ended->id])
            ->assertFormFieldExists('extra_time_slot_ids', fn ($field) => str_contains($field->getOptions()[$ended->id] ?? '', $past)
                && ! array_key_exists($this->slot->id, $field->getOptions()));
    }

    public function test_wizard_hides_database_errors_from_staff(): void
    {
        $this->mock(StaffBookingService::class)->shouldReceive('createForSlots')
            ->andThrow(new QueryException('sqlite', 'insert into booking_attendees', [], new \Exception('NOT NULL constraint failed')));

        $this->wizardWithTwoAdults()
            ->set('data.copy_contact_to_all', true)
            ->call('createBooking')
            ->assertNotified(__('booking.wizard.notifications.save_failed'));
    }

    public function test_new_booking_button_opens_the_wizard(): void
    {
        $this->actingAs($this->admin);

        $this->assertArrayNotHasKey('create', BookingResource::getPages());
        Livewire::test(ListBookings::class)
            ->assertActionHasUrl('new_booking', BookingWizard::getUrl());
    }

    public function test_edit_form_has_no_status_dropdown(): void
    {
        $this->apiCreate()->assertCreated();
        $this->actingAs($this->admin, 'web');

        Livewire::test(EditBooking::class, ['record' => Booking::sole()->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('booking_reference')
            ->assertFormFieldDoesNotExist('status');
    }

    public function test_edit_form_changes_contact_details_but_not_what_was_sold(): void
    {
        $this->apiCreate()->assertCreated();
        $booking = Booking::sole();
        $this->actingAs($this->admin, 'web'); // Sanctum::actingAs above switched the default guard
        $otherSlot = TimeSlot::create(['event_id' => $this->event->id, 'date' => $this->slot->date, 'start_time' => '12:00', 'end_time' => '13:00', 'max_attendees' => 50, 'is_active' => true]);
        $page = Livewire::test(EditBooking::class, ['record' => $booking->getRouteKey()]);
        $attendeeKey = array_key_first($page->get('data.attendees'));

        $page->set('data.time_slot_id', $otherSlot->id)
            ->set('data.quantity', 5)
            ->set('data.extra_services', [])
            ->set('data.total_price', '0.100')
            ->set("data.attendees.{$attendeeKey}.first_name", 'Mona')
            ->set("data.attendees.{$attendeeKey}.ticket_price", '0.100')
            ->call('save')
            ->assertHasNoFormErrors();

        $booking->refresh();
        $this->assertSame($this->slot->id, $booking->time_slot_id);
        $this->assertSame(1, $booking->quantity);
        $this->assertEquals(19, $booking->total_price);
        $this->assertSame(1, $booking->extraServices()->count());
        $this->assertSame('Mona', $booking->attendees->sole()->first_name);
        $this->assertEquals(15, $booking->attendees->sole()->ticket_price);
    }

    // ── Reschedule ──────────────────────────────────────────────────────────

    private function slot(Event $event, string $start, int $max = 50, int $daysAhead = 2): TimeSlot
    {
        return TimeSlot::create(['event_id' => $event->id, 'date' => now()->addDays($daysAhead)->format('Y-m-d'), 'start_time' => $start, 'end_time' => '23:00', 'max_attendees' => $max, 'is_active' => true]);
    }

    public function test_reschedule_moves_the_booking_and_its_seat_counters(): void
    {
        $this->apiCreate()->assertCreated();
        $booking = Booking::sole();
        $booking->attendees()->update(['pdf_path' => 'tickets/old.pdf']);
        Queue::fake();
        $this->actingAs($this->admin, 'web');
        $later = $this->slot($this->event, '15:00');
        $before = $this->slot->fresh()->current_bookings;

        Livewire::test(ListBookings::class)
            ->callTableAction('reschedule', $booking, ['event_date' => $later->date->format('Y-m-d'), 'time_slot_id' => $later->id, 'notify' => false])
            ->assertHasNoTableActionErrors()
            ->assertNotified();

        $booking->refresh();
        $this->assertSame($later->id, $booking->time_slot_id);
        $this->assertSame($later->date->format('Y-m-d'), $booking->event_date->format('Y-m-d'));
        $this->assertEquals(19, $booking->total_price);
        $this->assertSame($before - 1, $this->slot->fresh()->current_bookings);
        $this->assertSame(1, $later->fresh()->current_bookings);
        $this->assertNull($booking->attendees->sole()->pdf_path);
        Queue::assertPushed(GenerateAttendeeTicketAssets::class);

        Livewire::test(ViewBooking::class, ['record' => $booking->getRouteKey()])
            ->assertActionVisible('reschedule');
    }

    public function test_reschedule_refuses_full_slots_other_events_and_closed_bookings(): void
    {
        $this->apiCreate()->assertCreated();
        $booking = Booking::sole();

        $full = $this->slot($this->event, '15:00', max: 0);
        $foreign = $this->slot($this->makeEvent('other-event'), '15:00');

        foreach ([$full, $foreign] as $target) {
            try {
                $booking->reschedule($target->id);
                $this->fail('Rescheduled into slot '.$target->id);
            } catch (\Exception) {
            }
        }

        $booking->cancel('admin');
        $this->expectException(\Exception::class);
        $booking->reschedule($this->slot($this->event, '16:00')->id);
    }

    // ── Admin API (integrations) ────────────────────────────────────────────

    private function apiCreate(array $overrides = [], ?array $attendees = null)
    {
        Sanctum::actingAs($this->admin);

        return $this->postJson('/api/admin/bookings', array_merge([
            'event_id' => $this->event->id,
            'time_slot_id' => $this->slot->id,
            'event_date' => $this->slot->date->format('Y-m-d'),
            'attendees' => $attendees ?? [$this->attendee($this->adult->id, ['extra_service_ids' => [$this->guide->id]])],
            'payment' => ['method' => 'cash', 'amount' => 19],
        ], $overrides));
    }

    public function test_api_creates_a_priced_confirmed_booking_and_ignores_money_fields(): void
    {
        $this->apiCreate(['total_price' => 0.1, 'status' => 'refunded', 'ticket_price' => 0])
            ->assertCreated()
            ->assertJsonPath('data.status', 'confirmed');

        $booking = Booking::sole();
        $this->assertEquals(19, $booking->total_price);
        $this->assertSame(19.0, $booking->total_paid);
        $this->assertSame($this->admin->id, $booking->created_by);
    }

    public function test_hidden_name_fields_are_not_asked_for_by_the_wizard_the_api_or_the_edit_form(): void
    {
        $withoutName = Arr::except($this->attendee($this->adult->id), ['first_name', 'last_name']);
        $this->apiCreate(attendees: [$withoutName])->assertUnprocessable()->assertJsonValidationErrors(['attendees.0.first_name', 'attendees.0.last_name']);

        BookingSetting::set('show_first_name', '0');
        BookingSetting::set('show_last_name', '0');
        $this->apiCreate(attendees: [$withoutName])->assertCreated();
        $booking = Booking::sole();
        $this->assertSame(__('booking_attendee.fields.guest'), $booking->attendees->sole()->getFullName());

        $this->actingAs($this->admin, 'web');
        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->set('data.event_date', $this->slot->date->format('Y-m-d'))
            ->set('data.time_slot_id', $this->slot->id)
            ->set("data.ticket_quantities.{$this->adult->id}", 1)
            ->set('data.attendees', [$this->adult->id => [$withoutName]])
            ->set('data.payment_method', 'cash')
            ->call('createBooking')
            ->assertHasNoFormErrors();
        $this->assertSame(2, Booking::count());

        // Shown again: a booking sold without a name still saves.
        BookingSetting::set('show_first_name', '1');
        BookingSetting::set('show_last_name', '1');
        Livewire::test(EditBooking::class, ['record' => $booking->getRouteKey()])->call('save')->assertHasNoFormErrors();
        $this->assertSame('', $booking->attendees()->sole()->first_name);
    }

    public function test_api_respects_capacity_and_event_scoping(): void
    {
        $three = array_fill(0, 3, $this->attendee($this->adult->id));
        $this->apiCreate([], $three)->assertStatus(422);

        $cheap = $this->makeTicketType($this->makeEvent('other-event'), 1);
        $this->apiCreate([], [$this->attendee($cheap->id)])->assertStatus(422);

        $this->apiCreate(['attendees' => []])->assertStatus(422)->assertJsonValidationErrors('attendees');
        $this->assertSame(0, Booking::count());
    }

    public function test_api_status_changes_go_through_booking_methods(): void
    {
        $this->apiCreate()->assertCreated();
        $booking = Booking::sole();
        $url = "/api/admin/bookings/{$booking->id}";

        // No arbitrary column writes.
        $this->putJson($url, ['status' => 'pending'])->assertStatus(422);
        $this->putJson($url, ['total_price' => 0])->assertStatus(422);

        $this->putJson($url, ['status' => 'refunded', 'refund_reason' => 'Rain'])->assertOk();
        $booking->refresh();
        $this->assertSame('refunded', $booking->status);
        $this->assertSame('Rain', $booking->refund_reason);
        $this->assertEquals(19, $booking->total_price);

        // refunded → cancelled is not a valid move.
        $this->putJson($url, ['status' => 'cancelled'])->assertStatus(422);
    }

    public function test_api_reschedules_through_the_booking_method(): void
    {
        $this->apiCreate()->assertCreated();
        $booking = Booking::sole();
        $url = "/api/admin/bookings/{$booking->id}";
        $later = $this->slot($this->event, '15:00');
        $full = $this->slot($this->event, '16:00', max: 0);
        Mail::fake();

        // One change per request; full slots refused.
        $this->putJson($url, ['status' => 'cancelled', 'time_slot_id' => $later->id])->assertStatus(422);
        $this->putJson($url, ['time_slot_id' => $full->id])->assertStatus(422);

        $this->putJson($url, ['time_slot_id' => $later->id, 'notify' => false])
            ->assertOk()
            ->assertJsonPath('data.time_slot_id', $later->id);

        $this->assertSame($later->date->format('Y-m-d'), $booking->fresh()->event_date->format('Y-m-d'));
        $this->assertSame('confirmed', $booking->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_api_refuses_to_delete_a_booking_that_took_money(): void
    {
        $this->apiCreate()->assertCreated();

        $this->deleteJson('/api/admin/bookings/'.Booking::sole()->id)->assertStatus(422);
        $this->assertSame(1, Booking::count());
    }
}
