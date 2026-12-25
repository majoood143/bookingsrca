<?php

namespace Tests\Feature;

use App\Exports\StaffCollectionsExport;
use App\Filament\Pages\StaffCollectionsReport;
use App\Models\Booking;
use App\Models\User;
use App\Services\StaffBookingService;
use App\Services\StaffCollections;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Feature\Concerns\MakesAccessPointSales;
use Tests\TestCase;

// Cash and card money per staff member, by the day it changed hands.
class StaffCollectionsTest extends TestCase
{
    use MakesAccessPointSales, RefreshDatabase;

    private User $ahmed;

    private User $salma;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSale();
        $this->ahmed = $this->staff('Ahmed');
        $this->salma = $this->staff('Salma');
    }

    // One adult, 15.000, for the slot's own date.
    private function sellAs(User $user, array $payment = ['method' => 'cash']): Booking
    {
        $this->actingAs($user);

        return app(StaffBookingService::class)->createSale(
            $this->gate,
            ['event_id' => $this->event->id, 'time_slot_id' => $this->slot->id, 'event_date' => $this->slot->date->format('Y-m-d')],
            [['ticket_type_id' => $this->adult->id, 'first_name' => 'Walk-in', 'last_name' => '']],
            $payment, 15, (string) Str::uuid(),
        );
    }

    private function onDay(Carbon $day, ...$filters): Collection
    {
        return app(StaffCollections::class)->between($day->copy()->startOfDay(), $day->copy()->endOfDay(), ...$filters);
    }

    public function test_money_counts_on_the_day_it_was_taken(): void
    {
        $this->slot = $this->makeSlot($this->event, ['date' => today()->addDay()->format('Y-m-d')]);
        $this->sellAs($this->ahmed);

        $this->assertSame(15.0, $this->onDay(today())[$this->ahmed->id]['cash']);
        $this->assertCount(0, $this->onDay(today()->addDay()));
    }

    public function test_totals_per_person_and_method(): void
    {
        $this->sellAs($this->ahmed);
        $this->sellAs($this->ahmed, ['method' => 'split', 'cash_part' => 5, 'reference' => '1']);
        $this->sellAs($this->salma, ['method' => 'visa', 'reference' => '2']);

        $rows = $this->onDay(today());
        $pick = fn (User $user) => collect($rows[$user->id])->only(['name', 'sales', 'cash', 'visa', 'cash_to_hand_over', 'visa_net'])->all();

        $this->assertSame(['name' => 'Ahmed', 'sales' => 2, 'cash' => 20.0, 'visa' => 10.0, 'cash_to_hand_over' => 20.0, 'visa_net' => 10.0], $pick($this->ahmed));
        $this->assertSame(['name' => 'Salma', 'sales' => 1, 'cash' => 0.0, 'visa' => 15.0, 'cash_to_hand_over' => 0.0, 'visa_net' => 15.0], $pick($this->salma));
        $this->assertSame([$this->salma->id], $this->onDay(today(), $this->salma->id)->keys()->all());
    }

    public function test_refund_reduces_the_refunders_money_today(): void
    {
        $yesterday = today();
        $booking = $this->sellAs($this->ahmed);
        $this->travelTo(now()->addDay());
        $this->actingAs($this->salma);
        $booking->refund('Sick');

        $this->assertSame(15.0, $this->onDay($yesterday)[$this->ahmed->id]['cash_to_hand_over']);
        $today = $this->onDay(today());
        $this->assertSame([$this->salma->id], $today->keys()->all());
        $this->assertSame([0, 0.0, 15.0, -15.0], [$today[$this->salma->id]['sales'], $today[$this->salma->id]['cash'], $today[$this->salma->id]['cash_refunds'], $today[$this->salma->id]['cash_to_hand_over']]);
    }

    public function test_online_payments_are_excluded(): void
    {
        $booking = $this->sellAs($this->ahmed);
        $booking->payments()->create(['payment_method' => 'thawani', 'amount' => 99, 'recorded_by' => $this->ahmed->id]);
        $booking->payments()->create(['payment_method' => 'cash', 'amount' => 99, 'recorded_by' => null]);

        $rows = $this->onDay(today());

        $this->assertCount(1, $rows);
        $this->assertSame([15.0, 0.0, 0.0], [$rows[$this->ahmed->id]['cash'], $rows[$this->ahmed->id]['visa'], $rows[$this->ahmed->id]['other']]);
    }

    public function test_wizard_payments_show_under_office(): void
    {
        $this->sellAs($this->ahmed);
        app(StaffBookingService::class)->create(
            ['event_id' => $this->event->id, 'time_slot_id' => $this->slot->id, 'event_date' => today()->format('Y-m-d')],
            [['ticket_type_id' => $this->adult->id, 'first_name' => 'A', 'last_name' => 'B']],
            ['payment_method' => 'partial', 'amount' => 7],
        );

        $this->assertSame([15.0, 7.0], [$this->onDay(today())[$this->ahmed->id]['cash'], $this->onDay(today())[$this->ahmed->id]['other']]);
        $this->assertSame([0.0, 7.0], [$this->onDay(today(), null, 'office')[$this->ahmed->id]['cash'], $this->onDay(today(), null, 'office')[$this->ahmed->id]['other']]);
        $this->assertSame([15.0, 0.0], [$this->onDay(today(), null, $this->gate->id)[$this->ahmed->id]['cash'], $this->onDay(today(), null, $this->gate->id)[$this->ahmed->id]['other']]);
    }

    public function test_report_access(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->ahmed);
        $this->get(StaffCollectionsReport::getUrl())->assertForbidden();

        $this->actingAs($this->staff('Manager', 'View:StaffCollectionsReport'));
        $this->get(StaffCollectionsReport::getUrl())->assertOk();
    }

    public function test_report_shows_and_exports_the_same_totals(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->sellAs($this->ahmed);
        $this->sellAs($this->salma, ['method' => 'split', 'cash_part' => 4, 'reference' => '2']);
        $this->actingAs($this->staff('Manager', 'View:StaffCollectionsReport'));
        Excel::fake();

        $page = Livewire::test(StaffCollectionsReport::class)
            ->assertSee('Ahmed')->assertSee('Salma')
            ->assertSee('19.000')->assertSee('11.000')->assertSee('30.000');

        $page->set('data.staff_id', $this->salma->id)->assertDontSee('19.000');
        $page->set('data.staff_id', null)->callAction('downloadExcel');

        Excel::assertDownloaded('staff-collections-'.today()->format('Y-m-d').'.xlsx', function (StaffCollectionsExport $export) {
            $rows = $export->array();

            return $rows[0][0] === 'Ahmed' && end($rows)[2] === 19.0;
        });
    }
}
