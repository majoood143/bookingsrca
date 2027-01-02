<?php

namespace Tests\Feature;

use App\Filament\Resources\AccessPointResource;
use App\Filament\Resources\AccessPointResource\Pages\CreateAccessPoint;
use App\Filament\Resources\AccessPointResource\Pages\EditAccessPoint;
use App\Models\AccessPoint;
use App\Models\Booking;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

class AccessPointTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private function actingWith(string ...$permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $user;
    }

    private function bookedPoint(): AccessPoint
    {
        $point = AccessPoint::create(['name' => ['en' => 'Gate 1', 'ar' => 'البوابة 1']]);
        $event = $this->makeRentalEvent();
        $this->rentalBooking($event, [$this->rentalSlot($event, today()->addDay()->format('Y-m-d'), '18:00')], [
            'source' => Booking::SOURCE_ACCESS_POINT,
            'access_point_id' => $point->id,
        ]);

        return $point;
    }

    public function test_resource_needs_permission(): void
    {
        $this->actingWith();
        $this->get(AccessPointResource::getUrl('index'))->assertForbidden();

        $this->actingWith('ViewAny:AccessPoint');
        $this->get(AccessPointResource::getUrl('index'))->assertOk();
    }

    public function test_access_point_with_bookings_cannot_be_deleted(): void
    {
        $point = $this->bookedPoint();
        $this->actingWith('ViewAny:AccessPoint', 'View:AccessPoint', 'Update:AccessPoint', 'Delete:AccessPoint');

        Livewire::test(EditAccessPoint::class, ['record' => $point->id])->assertActionHidden(DeleteAction::class);

        $unused = AccessPoint::create(['name' => ['en' => 'Gate 2', 'ar' => 'البوابة 2']]);
        Livewire::test(EditAccessPoint::class, ['record' => $unused->id])->assertActionVisible(DeleteAction::class);

        $this->expectException(QueryException::class);
        $point->delete();
    }

    public function test_source_is_labelled_in_both_languages(): void
    {
        foreach (['en' => 'Access point', 'ar' => 'نقطة الدخول'] as $locale => $label) {
            $this->assertSame($label, __('booking.options.source.access_point', [], $locale));
            $this->assertSame($label, __('financial_report.sources.access_point', [], $locale));
        }
    }

    public function test_print_token_is_generated_when_a_printer_is_enabled(): void
    {
        $this->actingWith('ViewAny:AccessPoint', 'Create:AccessPoint');

        Livewire::test(CreateAccessPoint::class)
            ->fillForm(['name' => ['en' => 'Gate 1', 'ar' => 'البوابة 1'], 'has_printer' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $point = AccessPoint::sole();
        $this->assertSame(40, strlen($point->print_token));
        $this->assertStringNotContainsString($point->print_token, Activity::all()->toJson());

        $plain = AccessPoint::create(['name' => ['en' => 'Gate 2', 'ar' => 'البوابة 2']]);
        $this->assertNull($plain->print_token);
    }

    public function test_printing_from_the_sales_screen_is_switched_on_per_access_point(): void
    {
        $this->actingWith('ViewAny:AccessPoint', 'Create:AccessPoint');

        Livewire::test(CreateAccessPoint::class)
            ->assertFormFieldHidden('browser_print')
            ->fillForm(['name' => ['en' => 'Gate 1', 'ar' => 'البوابة 1'], 'has_printer' => true])
            ->assertFormFieldVisible('browser_print')
            ->assertFormSet(['print_by_default' => true, 'check_in_by_default' => true, 'ticket_copies' => 1, 'print_receipt' => false])
            ->fillForm(['browser_print' => true, 'print_by_default' => false, 'ticket_copies' => 2, 'print_receipt' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(AccessPoint::sole()->browser_print);
        $this->assertSame([false, true, 2, true], array_values(AccessPoint::sole()->only('print_by_default', 'check_in_by_default', 'ticket_copies', 'print_receipt')));
    }
}
