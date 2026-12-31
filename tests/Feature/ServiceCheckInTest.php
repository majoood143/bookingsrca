<?php

namespace Tests\Feature;

use App\Filament\Pages\ServiceCheckIn;
use App\Filament\Pages\ServiceEntriesReport;
use App\Filament\Resources\ExtraServiceResource\Pages\EditExtraService;
use App\Filament\Widgets\TodayServiceEntriesWidget;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\ServiceEntry;
use App\Models\TicketEntry;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Staff at a controlled extra service (e.g. a circus) scan the normal ticket QR; a booking
// gets in as many times as the units of that service it bought.
class ServiceCheckInTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private ExtraService $circus;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(now()->setTime(12, 0));
        $this->event = $this->makeEvent();
        $this->circus = $this->makeService($this->event);
    }

    private function makeEvent(): Event
    {
        $event = Event::create([
            'title' => ['en' => 'Expo', 'ar' => 'معرض'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'expo-'.uniqid(),
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'منظم'],
            'start_date' => today()->format('Y-m-d'),
            'end_date' => today()->addDays(3)->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
        ]);
        TicketType::create([
            'event_id' => $event->id, 'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''], 'price' => 2, 'quantity_available' => 100, 'is_active' => true,
        ]);

        return $event;
    }

    private function makeService(Event $event, string $name = 'Circus', bool $controlled = true): ExtraService
    {
        return ExtraService::create([
            'event_id' => $event->id, 'name' => ['en' => $name, 'ar' => $name], 'description' => ['en' => '', 'ar' => ''],
            'price' => 3, 'is_active' => true, 'requires_checkin' => $controlled,
        ]);
    }

    private function booking(int $tickets = 1, int $circus = 0, array $attributes = [], ?Event $event = null): Booking
    {
        $event ??= $this->event;
        $date = $attributes['event_date'] ?? today()->format('Y-m-d');
        $slot = TimeSlot::firstOrCreate(
            ['event_id' => $event->id, 'date' => $date, 'start_time' => '10:00', 'end_time' => '18:00'],
            ['max_attendees' => 50, 'is_active' => true],
        );
        $booking = Booking::create(array_merge([
            'event_id' => $event->id, 'time_slot_id' => $slot->id, 'ticket_type_id' => $event->ticketTypes()->value('id'),
            'event_date' => $date, 'quantity' => $tickets, 'ticket_price' => 2, 'services_price' => 0, 'total_price' => 2,
            'status' => 'confirmed', 'payment_status' => 'paid',
        ], $attributes));
        foreach (range(1, $tickets) as $n) {
            BookingAttendee::create([
                'booking_id' => $booking->id, 'ticket_type_id' => $booking->ticket_type_id, 'ticket_price' => 2,
                'first_name' => "Guest {$n}", 'last_name' => 'Test', 'email' => 'g@example.com', 'phone' => '95512928',
            ]);
        }
        if ($circus) {
            $booking->extraServices()->attach($this->circus->id, ['quantity' => $circus, 'price' => 3]);
        }

        return $booking->load('attendees');
    }

    public function test_booking_pdf_header_qr_link_admits_one_unit_per_scan(): void
    {
        $this->signIn();
        $booking = $this->booking(tickets: 2, circus: 2);
        $link = route('booking.success', $booking->booking_reference);

        $this->scan($link)->assertSet('scanResult.status', 'success');
        $this->assertSame(1, $this->circus->usedBy($booking));
        $this->scan($link)->assertSet('scanResult.status', 'success');
        $this->scan($link)->assertSet('scanResult.status', 'danger');
        $this->assertSame(2, $this->circus->usedBy($booking));
        $this->scan(route('booking.success', 'BK-UNKNOWN1'))->assertSet('scanResult.title', __('service_check_in.refusals.not_found'));
    }

    private function signIn(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
    }

    private function scan(string $code, ?ExtraService $service = null)
    {
        return Livewire::test(ServiceCheckIn::class)
            ->set('serviceId', ($service ?? $this->circus)->id)
            ->set('data.code', $code)
            ->call('search');
    }

    private function assertRefused(string $reason, string $code, ?ExtraService $service = null): void
    {
        $this->scan($code, $service)
            ->assertSet('scanResult.status', 'danger')
            ->assertSet('scanResult.title', __("service_check_in.refusals.{$reason}"));
    }

    public function test_any_ticket_of_the_booking_gets_in_until_the_bought_units_are_used(): void
    {
        $this->signIn();
        [$first, $second, $third] = $this->booking(tickets: 4, circus: 2)->attendees->all();

        $this->scan(strtolower($first->ticket_number))
            ->assertSet('scanResult.status', 'success')
            ->assertSee(__('service_check_in.used', ['used' => 1, 'bought' => 2]));
        $this->scan($second->ticket_number)->assertSet('scanResult.status', 'success');
        $this->assertRefused('all_used', $third->ticket_number);

        $this->assertSame(2, ServiceEntry::count());
        // Event entry is a separate record and stays untouched.
        $this->assertSame(0, TicketEntry::count());
        $this->assertFalse($first->fresh()->checked_in);
    }

    public function test_tickets_without_the_service_or_not_valid_are_refused(): void
    {
        $this->signIn();
        $this->assertRefused('not_bought', $this->booking()->attendees[0]->ticket_number);
        $this->assertRefused('not_found', 'TKT-NOPE');
        $this->assertRefused('not_found', $this->booking(event: $this->makeEvent())->attendees[0]->ticket_number);
        foreach (['pending', 'cancelled', 'refunded'] as $status) {
            $this->assertRefused('not_confirmed', $this->booking(1, 1, ['status' => $status])->attendees[0]->ticket_number);
        }
        foreach ([today()->addDay(), today()->subDay()] as $day) {
            $this->assertRefused('wrong_date', $this->booking(1, 1, ['event_date' => $day->format('Y-m-d')])->attendees[0]->ticket_number);
        }
        $this->assertSame(0, ServiceEntry::count());
    }

    public function test_mobile_number_finds_the_booking_that_may_enter(): void
    {
        $this->signIn();
        $this->assertRefused('not_found', '95512928');
        $this->booking(1, 1, ['event_date' => today()->addDay()->format('Y-m-d')]);
        $this->booking(1, 1, event: $this->makeEvent());
        $this->assertRefused('wrong_date', '95512928');
        $booking = $this->booking(tickets: 2, circus: 3);

        foreach (['95512928', '+968 9551 2928', '٩٥٥١٢٩٢٨'] as $typed) {
            $this->scan($typed)->assertSet('scanResult.status', 'success')->assertSet('candidates', []);
        }
        $this->assertSame(3, $this->circus->usedBy($booking));
        $this->assertRefused('all_used', '95512928');
        $this->assertRefused('not_found', 'TKT-95512928');
        $this->assertRefused('not_found', '95512929');
    }

    public function test_mobile_number_with_several_bookings_asks_which_one(): void
    {
        $this->signIn();
        $first = $this->booking(1, 1);
        $second = $this->booking(1, 1);
        $unlisted = $this->booking(1, 0);

        $page = $this->scan('95512928')
            ->assertSet('scanResult.status', 'warning')
            ->assertSee([$first->booking_reference, $second->booking_reference])
            ->assertDontSee($unlisted->booking_reference);
        $this->assertSame(0, ServiceEntry::count());

        $page->call('chooseCandidate', $unlisted->attendees[0]->id);
        $this->assertSame(0, ServiceEntry::count());

        $page->call('chooseCandidate', $second->attendees[0]->id)
            ->assertSet('scanResult.status', 'success')
            ->assertSet('candidates', []);
        $this->assertSame([0, 1], [$this->circus->usedBy($first), $this->circus->usedBy($second)]);
    }

    public function test_services_are_counted_apart_and_uncontrolled_ones_cannot_be_scanned(): void
    {
        $this->signIn();
        $rides = $this->makeService($this->event, 'Rides');
        $lunch = $this->makeService($this->event, 'Lunch', controlled: false);
        $booking = $this->booking(1, 1);
        $booking->extraServices()->attach([$rides->id => ['quantity' => 1, 'price' => 3], $lunch->id => ['quantity' => 1, 'price' => 3]]);
        $code = $booking->attendees[0]->ticket_number;

        $this->scan($code)->assertSet('scanResult.status', 'success')->assertSee('Rides')->assertDontSee('Lunch');
        $this->scan($code, $rides)->assertSet('scanResult.status', 'success');
        $this->assertRefused('choose_service', $code, $lunch);
        $this->assertSame(2, ServiceEntry::count());
    }

    public function test_undo_gives_the_last_unit_back_once(): void
    {
        $this->signIn();
        $code = $this->booking(1, 2)->attendees[0]->ticket_number;
        $this->scan($code);

        $this->scan($code)->call('undo')->assertSet('scanResult', null)->call('undo');
        $this->assertSame(1, ServiceEntry::count());
        $this->scan($code)->assertSet('scanResult.status', 'success');
    }

    public function test_report_shows_sold_entered_unused_and_busiest_hour_per_service(): void
    {
        $this->signIn();
        $code = $this->booking(4, 3)->attendees[0]->ticket_number;
        $this->scan($code);
        $this->scan($code);
        $refunded = $this->booking(1, 1);
        $this->scan($refunded->attendees[0]->ticket_number);
        $refunded->update(['status' => 'refunded']);
        $this->booking(1, 5, ['event_date' => today()->addDay()->format('Y-m-d')]);
        $lunch = $this->makeService($this->event, 'Lunch', controlled: false);
        $other = $this->makeService($this->makeEvent(), 'Other');

        $row = fn ($page, array $expected) => collect($expected)->each(fn ($value, $column) => $page->assertTableColumnStateSet($column, $value, $this->circus));

        $page = Livewire::test(ServiceEntriesReport::class)
            ->assertCanSeeTableRecords([$this->circus, $other])
            ->assertCanNotSeeTableRecords([$lunch]);
        $row($page, ['sold' => 8, 'entered' => 2, 'unused' => 6, 'peak_hour' => '12:00']);

        $page->filterTable('event', $this->event->id)
            ->filterTable('ticket_date', ['from' => today()->format('Y-m-d'), 'until' => today()->format('Y-m-d')])
            ->assertCanSeeTableRecords([$this->circus])
            ->assertCanNotSeeTableRecords([$other]);
        $row($page, ['sold' => 3, 'entered' => 2, 'unused' => 1]);
    }

    public function test_dashboard_widget_has_a_card_per_controlled_service_with_tickets_today(): void
    {
        $this->signIn();
        $this->assertFalse(TodayServiceEntriesWidget::canView());
        $this->booking(1, 5, ['event_date' => today()->addDay()->format('Y-m-d')]);
        $this->assertFalse(TodayServiceEntriesWidget::canView());

        $lunch = $this->makeService($this->event, 'Lunch', controlled: false);
        $this->makeService($this->event, 'Rides');
        $booking = $this->booking(4, 3);
        $booking->extraServices()->attach($lunch->id, ['quantity' => 1, 'price' => 3]);
        $this->scan($booking->attendees[0]->ticket_number);

        $this->assertTrue(TodayServiceEntriesWidget::canView());
        Livewire::test(TodayServiceEntriesWidget::class)
            ->assertSee('Circus — '.$this->event->title)
            ->assertSee(__('widgets.today_service_entries.value', ['entered' => 1, 'sold' => 3]))
            ->assertSee(__('widgets.today_service_entries.description', ['unused' => 2, 'hour' => '12:00']))
            ->assertDontSee('Lunch')
            ->assertDontSee('Rides');
    }

    public function test_dashboard_widget_permission_is_offered_in_roles_and_given_to_super_admin(): void
    {
        $this->booking(1, 1);
        Permission::findOrCreate('View:BookingOverviewWidget', 'web'); // an install that already ran shield:generate
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));

        (require database_path('migrations/2026_12_25_000007_create_service_entries_widget_permission.php'))->up();

        $this->assertArrayHasKey(TodayServiceEntriesWidget::class, FilamentShield::getWidgets());
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->assertFalse(TodayServiceEntriesWidget::canView());
        $this->actingAs($admin);
        $this->assertTrue(TodayServiceEntriesWidget::canView());
    }

    public function test_admin_turns_check_in_on_for_a_service(): void
    {
        $this->signIn();
        $lunch = $this->makeService($this->event, 'Lunch', controlled: false);

        Livewire::test(EditExtraService::class, ['record' => $lunch->id])
            ->fillForm(['requires_checkin' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($lunch->fresh()->requires_checkin);
    }

    public function test_pages_need_their_permissions_and_the_migration_gives_them_to_super_admin(): void
    {
        Permission::findOrCreate('View:BookingOverviewWidget', 'web'); // an install that already ran shield:generate
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $staff = User::factory()->create(['is_active' => true]);

        (require database_path('migrations/2026_12_25_000006_create_service_check_in_permissions.php'))->up();

        foreach ([ServiceCheckIn::class, ServiceEntriesReport::class] as $page) {
            $this->actingAs($staff)->get($page::getUrl())->assertForbidden();
            $this->actingAs($user)->get($page::getUrl())->assertOk();
        }
    }
}
