<?php

namespace Tests\Feature;

use App\Filament\Pages\CourtSchedule;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\User;
use App\Services\SeatAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Staff see the day's courts × hours, and block or free time on a court.
class CourtScheduleTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $court1;

    private Event $court2;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app()->setLocale('en');
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(9, 0));
        $this->court1 = $this->makeRentalEvent();
        $this->court2 = $this->makeRentalEvent(['title' => ['en' => 'Padel Court 2', 'ar' => 'ملعب بادل 2']]);
        $this->date = today()->addDay()->format('Y-m-d');
    }

    private function userWith(array $permissions): User
    {
        $role = Role::findOrCreate('schedule_test_'.md5(implode(',', $permissions)), 'web');
        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function bookCourt1(array $starts): Booking
    {
        $booking = $this->rentalBooking($this->court1, array_map(fn ($s) => $this->rentalSlot($this->court1, $this->date, $s), $starts), [
            'status' => Booking::STATUS_CONFIRMED,
            'payment_status' => 'partial',
            'total_price' => 30,
        ]);
        $booking->attendees()->create(['ticket_type_id' => $this->court1->rentalTicketType()->id, 'first_name' => 'Ali', 'last_name' => 'Said', 'email' => '', 'phone' => '+96891234567']);
        $booking->payments()->create(['payment_method' => 'thawani', 'amount' => 9]);

        return $booking;
    }

    public function test_schedule_requires_page_permission(): void
    {
        $this->actingAs($this->userWith([]))->get('/admin/court-schedule')->assertForbidden();
        $this->actingAs($this->userWith(['View:CourtSchedule']))->get('/admin/court-schedule')->assertSuccessful();
    }

    public function test_grid_shows_free_booked_and_blocked(): void
    {
        $booking = $this->bookCourt1(['18:00', '19:00']);
        $this->rentalSlot($this->court2, $this->date, '21:00')->update(['is_active' => false]);

        $grid = CourtSchedule::grid($this->date);
        $rows = collect($grid['rows'])->keyBy('time');

        $this->assertSame([$this->court1->id, $this->court2->id], $grid['courts']->pluck('id')->all());
        $this->assertSame('booked', $rows['18:00']['cells'][$this->court1->id]['state']);
        $this->assertSame($booking->id, $rows['19:00']['cells'][$this->court1->id]['booking']->id);
        $this->assertSame('blocked', $rows['21:00']['cells'][$this->court2->id]['state']);
        $this->assertSame('free', $rows['16:00']['cells'][$this->court2->id]['state']);
    }

    public function test_page_shows_booker_and_balance(): void
    {
        $this->bookCourt1(['18:00']);

        Livewire::actingAs($this->userWith(['View:CourtSchedule']))
            ->test(CourtSchedule::class)
            ->set('date', $this->date)
            ->assertSee('Ali Said')
            ->assertSee('+96891234567')
            ->assertSee('21.000');
    }

    public function test_block_skips_booked_slots(): void
    {
        $this->bookCourt1(['18:00', '19:00']);

        $result = CourtSchedule::blockRange($this->court1, $this->date, '18:00', '21:00', true);

        $this->assertSame(1, $result['changed']);
        $this->assertCount(2, $result['skipped']);
        $this->assertFalse($this->rentalSlot($this->court1, $this->date, '20:00')->is_active);
        $this->assertTrue($this->rentalSlot($this->court1, $this->date, '18:00')->is_active);
    }

    public function test_unblock_only_touches_the_range(): void
    {
        CourtSchedule::blockRange($this->court1, $this->date, '16:00', '22:00', true);
        CourtSchedule::blockRange($this->court1, $this->date, '20:00', '22:00', false);

        $this->assertTrue($this->rentalSlot($this->court1, $this->date, '20:00')->is_active);
        $this->assertTrue($this->rentalSlot($this->court1, $this->date, '21:00')->is_active);
        $this->assertFalse($this->rentalSlot($this->court1, $this->date, '19:00')->is_active);
    }

    public function test_blocked_slot_cannot_be_sold(): void
    {
        CourtSchedule::blockRange($this->court1, $this->date, '18:00', '19:00', true);

        $this->expectException(\Exception::class);
        DB::transaction(fn () => app(SeatAllocationService::class)->lockAndPriceRental(
            $this->court1->id, [$this->rentalSlot($this->court1, $this->date, '18:00')->id]
        ));
    }

    public function test_block_action_from_the_page(): void
    {
        Livewire::actingAs($this->userWith(['View:CourtSchedule']))
            ->test(CourtSchedule::class)
            ->callAction('block', ['court' => $this->court2->id, 'date' => $this->date, 'from' => '16:00', 'to' => '18:00'])
            ->assertHasNoActionErrors();

        $this->assertFalse($this->rentalSlot($this->court2, $this->date, '17:00')->is_active);
        $this->assertTrue($this->rentalSlot($this->court2, $this->date, '18:00')->is_active);
    }
}
