<?php

namespace Tests\Feature;

use App\Filament\Pages\BookingWizard;
use App\Filament\Pages\CourtSchedule;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\User;
use App\Services\SeatAllocationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
        $this->assertSame($booking->id, $rows['18:00']['cells'][$this->court1->id]['booking']->id);
        $this->assertSame('covered', $rows['19:00']['cells'][$this->court1->id]['state']);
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
            ->assertSee('96891234567')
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

    public function test_a_two_hour_booking_is_one_block(): void
    {
        $booking = $this->bookCourt1(['18:00', '19:00']);
        $rows = collect(CourtSchedule::grid($this->date)['rows'])->keyBy('time');

        $this->assertSame(2, $rows['18:00']['cells'][$this->court1->id]['span']);
        $this->assertSame('covered', $rows['19:00']['cells'][$this->court1->id]['state']);
        $this->assertSame($booking->id, $rows['18:00']['cells'][$this->court1->id]['booking']->id);
        $this->assertSame(1, $rows['18:00']['cells'][$this->court2->id]['span']);

        Livewire::actingAs($this->userWith(['View:CourtSchedule']))->test(CourtSchedule::class)
            ->set('date', $this->date)
            ->assertSeeHtml('rowspan="2"');
    }

    public function test_booked_cells_say_paid_balance_or_unpaid(): void
    {
        $this->bookCourt1(['18:00']);                                          // 9 of 30 paid
        $paid = $this->rentalBooking($this->court2, [$this->rentalSlot($this->court2, $this->date, '18:00')], ['status' => Booking::STATUS_CONFIRMED, 'total_price' => 15]);
        $paid->payments()->create(['payment_method' => 'cash', 'amount' => 15]);
        $this->rentalBooking($this->court2, [$this->rentalSlot($this->court2, $this->date, '19:00')]); // pending, awaiting payment

        $rows = collect(CourtSchedule::grid($this->date)['rows'])->keyBy('time');

        $this->assertSame('balance', $rows['18:00']['cells'][$this->court1->id]['payment']);
        $this->assertEquals(21.0, $rows['18:00']['cells'][$this->court1->id]['balance']);
        $this->assertSame('paid', $rows['18:00']['cells'][$this->court2->id]['payment']);
        $this->assertSame('unpaid', $rows['19:00']['cells'][$this->court2->id]['payment']);
    }

    public function test_rows_know_past_and_now(): void
    {
        $this->travelTo(Carbon::parse($this->date.' 18:30'));
        $rows = collect(CourtSchedule::grid($this->date)['rows'])->keyBy('time');

        $this->assertSame('past', $rows['17:00']['when']);
        $this->assertSame('now', $rows['18:00']['when']);
        $this->assertSame('later', $rows['19:00']['when']);
    }

    public function test_day_summary(): void
    {
        $this->bookCourt1(['18:00', '19:00']);                                 // 30 total, 9 paid
        CourtSchedule::blockRange($this->court2, $this->date, '21:00', '22:00', true);

        $summary = CourtSchedule::grid($this->date)['summary'];

        // 2 courts × 6 hours, one blocked = 11 bookable hours; 2 booked.
        $this->assertSame(11.0, $summary['open_hours']);
        $this->assertSame(2.0, $summary['booked_hours']);
        $this->assertSame(18, $summary['percent']);
        $this->assertEquals(9.0, $summary['paid']);
        $this->assertEquals(21.0, $summary['to_collect']);
    }

    public function test_clicking_a_cell_blocks_or_unblocks_that_hour(): void
    {
        $slot = $this->rentalSlot($this->court1, $this->date, '17:00');
        $page = Livewire::actingAs($this->userWith(['View:CourtSchedule']))->test(CourtSchedule::class)->set('date', $this->date);

        $page->call('setBlocked', $slot->id, true);
        $this->assertFalse($slot->fresh()->is_active);

        $page->call('setBlocked', $slot->id, false);
        $this->assertTrue($slot->fresh()->is_active);

        $booked = $this->bookCourt1(['18:00'])->timeSlots->first();
        $page->call('setBlocked', $booked->id, true);
        $this->assertTrue($booked->fresh()->is_active);
    }

    public function test_block_range_after_midnight_uses_the_evening(): void
    {
        $late = $this->makeRentalEvent(['rental_opening_hours' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], ['open' => '20:00', 'close' => '02:00'])]);
        $next = Carbon::parse($this->date)->addDay()->format('Y-m-d');

        $result = CourtSchedule::blockRange($late, $this->date, '00:00', '01:00', true);

        $this->assertSame(1, $result['changed']);
        $this->assertFalse($this->rentalSlot($late, $next, '00:00')->is_active);
        $this->assertTrue($this->rentalSlot($late, $next, '01:00')->is_active);
    }

    public function test_book_this_hour_opens_the_wizard_filled_in(): void
    {
        $user = $this->userWith(['View:CourtSchedule', 'View:BookingWizard']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $slot = $this->rentalSlot($this->court2, $this->date, '20:00');

        Livewire::actingAs($user)->withQueryParams(['time_slot_id' => $slot->id])->test(BookingWizard::class)
            ->assertSet('data.event_id', $this->court2->id)
            ->assertSet('data.event_date', $this->date)
            ->assertSet('data.time_slot_id', $slot->id)
            ->assertSet('data.rental_duration', 60)
            ->assertSet('data.total_price', '15.000');
    }
}
