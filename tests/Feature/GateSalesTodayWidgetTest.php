<?php

namespace Tests\Feature;

use App\Filament\Pages\StaffCollectionsReport;
use App\Filament\Widgets\GateSalesTodayWidget;
use App\Models\AccessPoint;
use App\Models\Booking;
use App\Models\User;
use App\Services\StaffBookingService;
use App\Services\StaffCollections;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\MakesAccessPointSales;
use Tests\TestCase;

// The dashboard's cash and card money per access point, today.
class GateSalesTodayWidgetTest extends TestCase
{
    use MakesAccessPointSales, RefreshDatabase;

    private const PERMISSION = 'View:GateSalesTodayWidget';

    private AccessPoint $harbour;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSale();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->harbour = AccessPoint::create(['name' => ['en' => 'Harbour gate', 'ar' => 'بوابة الميناء']]);
        $this->actingAs($this->staff('Boss', self::PERMISSION));
    }

    // One adult, 15.000.
    private function sell(User $by, AccessPoint $at, array $payment = ['method' => 'cash']): Booking
    {
        $boss = auth()->user();
        $this->actingAs($by);
        $booking = app(StaffBookingService::class)->createSale(
            $at,
            ['event_id' => $this->event->id, 'time_slot_id' => $this->slot->id, 'event_date' => $this->slot->date->format('Y-m-d')],
            [['ticket_type_id' => $this->adult->id, 'first_name' => 'Walk-in', 'last_name' => '']],
            $payment, 15, (string) Str::uuid(),
        );
        $this->actingAs($boss);

        return $booking;
    }

    /** @return array<string, array{int, float, float}> gate => sales, cash, visa */
    private function gates(): array
    {
        return Livewire::test(GateSalesTodayWidget::class)->instance()->gates()
            ->mapWithKeys(fn ($gate) => [$gate['name'] => [$gate['sales'], $gate['cash_to_hand_over'], $gate['visa_net']]])->all();
    }

    public function test_each_gate_adds_up_its_staff_and_matches_the_report(): void
    {
        [$ahmed, $salma] = [$this->staff('Ahmed'), $this->staff('Salma')];
        $this->sell($ahmed, $this->gate);
        $this->sell($salma, $this->gate, ['method' => 'split', 'cash_part' => 5, 'reference' => '1']);
        $this->sell($salma, $this->harbour, ['method' => 'visa', 'reference' => '2']);

        $this->assertSame(['Gate 1' => [2, 20.0, 10.0], 'Harbour gate' => [1, 0.0, 15.0]], $this->gates());

        $report = app(StaffCollections::class)->between(today(), today()->endOfDay());
        $this->assertSame([3, 20.0, 25.0], [$report->sum('sales'), $report->sum('cash_to_hand_over'), $report->sum('visa_net')]);
        Livewire::test(GateSalesTodayWidget::class)->assertSee('Gate 1')->assertSee('Harbour gate')->assertSee('20.000')->assertSee('25.000');
    }

    public function test_a_refund_is_taken_off_and_a_switched_off_gate_still_counts(): void
    {
        $ahmed = $this->staff('Ahmed');
        $this->sell($ahmed, $this->gate);
        $refunded = $this->sell($ahmed, $this->gate);
        $this->actingAs($ahmed);
        $refunded->refund();
        $this->gate->update(['is_active' => false]);

        $this->assertSame(['Gate 1' => [2, 15.0, 0.0]], $this->gates());
    }

    public function test_it_shows_only_on_days_with_gate_money(): void
    {
        $this->assertFalse(GateSalesTodayWidget::canView());

        $ahmed = $this->staff('Ahmed');
        $booking = $this->sell($ahmed, $this->gate);
        $this->assertTrue(GateSalesTodayWidget::canView());

        $this->travelTo(now()->addDay());
        $this->assertFalse(GateSalesTodayWidget::canView());
        // Left open past midnight, the numbers start again.
        Livewire::test(GateSalesTodayWidget::class)->assertSee(__('access_point.sale.no_sales'));

        $booking->refund();
        $this->assertTrue(GateSalesTodayWidget::canView());
        $this->assertSame(['Gate 1' => [0, -15.0, 0.0]], $this->gates());
    }

    public function test_the_report_link_is_only_for_people_who_may_open_it(): void
    {
        $this->sell($this->staff('Ahmed'), $this->gate);

        Livewire::test(GateSalesTodayWidget::class)->assertDontSee(StaffCollectionsReport::getUrl());
        $this->actingAs($this->staff('Manager', self::PERMISSION, 'View:StaffCollectionsReport'));
        Livewire::test(GateSalesTodayWidget::class)->assertSee(StaffCollectionsReport::getUrl());
    }

    public function test_the_permission_is_offered_in_roles_and_decides_who_sees_it(): void
    {
        $this->sell($this->staff('Ahmed'), $this->gate);
        $admin = $this->staff('Admin');
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        Permission::where('name', self::PERMISSION)->delete();
        Permission::findOrCreate('View:BookingOverviewWidget', 'web'); // an install that already ran shield:generate

        (require database_path('migrations/2026_12_25_000008_create_gate_sales_widget_permission.php'))->up();

        $this->assertSame([self::PERMISSION => 'Gate sales today'], FilamentShield::getWidgets()[GateSalesTodayWidget::class]['permissions']);
        $this->actingAs($this->staff('Gate staff', 'View:AccessPointSale'));
        $this->assertFalse(GateSalesTodayWidget::canView());
        $this->actingAs($admin->fresh());
        $this->assertTrue(GateSalesTodayWidget::canView());
    }

    public function test_the_dashboard_shows_it(): void
    {
        $this->sell($this->staff('Ahmed'), $this->gate);

        $this->get(Filament::getPanel('admin')->getUrl())->assertOk()->assertSeeLivewire(GateSalesTodayWidget::class);
    }
}
