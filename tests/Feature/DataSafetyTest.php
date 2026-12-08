<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\EventResource\Pages\ListEvents;
use App\Filament\Resources\TimeSlotResource\Pages\ListTimeSlots;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\PromoCode;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\PromoCodeService;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// AUDIT #24-#26: money records survive admin deletes, promo limits hold under load,
// gateway secrets never reach the activity log.
class DataSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private TimeSlot $slot;

    private TicketType $adult;

    protected function setUp(): void
    {
        parent::setUp();

        $this->event = Event::create([
            'title' => ['en' => 'Test Event', 'ar' => 'فعالية'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'test-event',
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => 'Org',
            'start_date' => now()->addDay()->format('Y-m-d'),
            'end_date' => now()->addMonth()->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
        ]);
        $this->slot = TimeSlot::create([
            'event_id' => $this->event->id,
            'date' => now()->addDay()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '11:00',
            'max_attendees' => 50,
            'is_active' => true,
        ]);
        $this->adult = $this->ticketType('Adult');
    }

    private function ticketType(string $name): TicketType
    {
        return TicketType::create([
            'event_id' => $this->event->id,
            'name' => ['en' => $name, 'ar' => $name],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 10,
            'quantity_available' => 100,
            'is_active' => true,
        ]);
    }

    private function booking(array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'event_id' => $this->event->id,
            'time_slot_id' => $this->slot->id,
            'ticket_type_id' => $this->adult->id,
            'event_date' => $this->slot->date,
            'quantity' => 1,
            'ticket_price' => 10,
            'services_price' => 0,
            'total_price' => 10,
            'source' => 'online',
            'status' => 'confirmed',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ], $overrides));
    }

    private function assertDeleteRefused(callable $delete): void
    {
        try {
            $delete();
            $this->fail('The delete went through.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_parents_of_bookings_cannot_be_deleted_from_under_them(): void
    {
        $booking = $this->booking();
        $booking->payments()->create(['payment_method' => 'cash', 'amount' => 10]);

        // A child type used only on an attendee row (mixed booking) is protected too.
        $child = $this->ticketType('Child');
        BookingAttendee::create(['booking_id' => $booking->id, 'ticket_type_id' => $child->id, 'ticket_price' => 10, 'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.com']);

        $this->assertDeleteRefused(fn () => $this->event->delete());
        $this->assertDeleteRefused(fn () => $this->slot->delete());
        $this->assertDeleteRefused(fn () => $this->adult->delete());
        $this->assertDeleteRefused(fn () => $child->delete());
        $this->assertDeleteRefused(fn () => $booking->delete());

        $this->assertSame(1, $booking->payments()->count());
        $this->assertSame(1, $booking->attendees()->count());
    }

    private function actingAsAdmin(): void
    {
        $role = Role::findOrCreate('super_admin', 'web');
        foreach (['Event', 'TimeSlot', 'Booking'] as $model) {
            foreach (['ViewAny', 'Delete', 'DeleteAny'] as $ability) {
                $role->givePermissionTo(Permission::findOrCreate("{$ability}:{$model}", 'web'));
            }
        }
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole($role);
        $this->actingAs($admin);
    }

    public function test_admin_event_delete_is_refused_with_a_message_when_it_has_bookings(): void
    {
        $this->actingAsAdmin();
        $this->booking();

        Livewire::test(ListEvents::class)
            ->callTableAction(DeleteAction::class, $this->event)
            ->assertNotified();

        $this->assertModelExists($this->event);
    }

    // Filament ignores a before() hook's return value: these guards used to warn, then delete anyway.
    public function test_time_slot_delete_guard_really_stops_the_delete(): void
    {
        $this->actingAsAdmin();
        $this->booking(['status' => 'cancelled', 'payment_status' => 'failed']);

        Livewire::test(ListTimeSlots::class)
            ->callTableAction(DeleteAction::class, $this->slot)
            ->assertNotified();

        $this->assertModelExists($this->slot);
    }

    public function test_bulk_delete_keeps_bookings_that_took_money_and_allows_unpaid_leftovers(): void
    {
        $this->actingAsAdmin();
        $paid = $this->booking();
        $abandoned = $this->booking(['status' => 'cancelled', 'payment_status' => 'failed']);

        Livewire::test(ListBookings::class)
            ->callTableBulkAction(DeleteBulkAction::class, [$paid, $abandoned])
            ->assertNotified();
        $this->assertModelExists($paid);
        $this->assertModelExists($abandoned);

        Livewire::test(ListBookings::class)->callTableBulkAction(DeleteBulkAction::class, [$abandoned]);
        $this->assertModelMissing($abandoned);
    }

    public function test_old_activity_log_entries_with_secrets_are_masked_by_the_migration(): void
    {
        $setting = BookingSetting::create(['key' => 'nbo.resource_key', 'value' => 'x']);
        Activity::query()->delete();
        activity()->performedOn($setting)->withProperties(['attributes' => ['key' => 'nbo.resource_key', 'value' => 'RK_PLAIN'], 'old' => ['value' => 'RK_OLDER']])->log('updated');
        activity()->performedOn(BookingSetting::create(['key' => 'test_plain_setting', 'value' => 'x']))->withProperties(['attributes' => ['key' => 'test_plain_setting', 'value' => 'Kept']])->log('updated');

        (include database_path('migrations/2026_12_03_000002_mask_secret_settings_in_activity_log.php'))->up();

        $logged = Activity::all()->map->properties->toJson();
        $this->assertStringNotContainsString('RK_', $logged);
        $this->assertStringContainsString('Kept', $logged);
    }

    public function test_pending_bookings_reserve_promo_uses(): void
    {
        $promo = PromoCode::create([
            'code' => 'LAUNCH', 'name' => 'Launch', 'discount_type' => 'percentage',
            'discount_value' => 50, 'max_uses' => 1, 'is_active' => true,
        ]);
        $service = app(PromoCodeService::class);

        $this->assertTrue($service->validate('LAUNCH', $this->event->id, 10)['valid']);

        // First customer is still on the payment page: the only use is taken.
        $pending = $this->booking(['status' => 'pending', 'payment_status' => 'pending', 'promo_code_id' => $promo->id]);
        $this->assertFalse($service->validate('LAUNCH', $this->event->id, 10)['valid']);

        // Their payment failed: the use is free again.
        $pending->update(['payment_status' => 'failed']);
        $this->assertTrue($service->validate('LAUNCH', $this->event->id, 10)['valid']);
    }

    public function test_secret_settings_are_masked_in_the_activity_log(): void
    {
        BookingSetting::set('thawani.secret_key', 'sk_live_REAL');
        BookingSetting::set('thawani.secret_key', 'sk_live_NEWER');
        BookingSetting::set('site_name_en', 'My Venue');

        $logged = Activity::where('subject_type', BookingSetting::class)->get()->map->properties->toJson();

        $this->assertStringNotContainsString('sk_live_', $logged);
        $this->assertStringContainsString('My Venue', $logged);
    }
}
