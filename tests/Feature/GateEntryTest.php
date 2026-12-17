<?php

namespace Tests\Feature;

use App\Filament\Pages\AttendeeCheckIn;
use App\Filament\Pages\GateEntriesReport;
use App\Filament\Pages\Reports;
use App\Filament\Pages\Settings\GeneralSettings;
use App\Filament\Pages\VisitorReport;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Filament\Widgets\BookingOverviewWidget;
use App\Filament\Widgets\TodayEntriesWidget;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TicketEntry;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use App\Support\EventInsightsReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// A hall gate posts a scanned ticket to /api/gate/scan; the event decides how many
// times one ticket may enter, and every entry is logged and counted in the reports.
class GateEntryTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'gate-token-gate-token-gate-token-gate-01';

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(now()->setTime(12, 0));
        $this->event = $this->makeEvent(self::TOKEN);
    }

    private function makeEvent(string $token, array $attributes = []): Event
    {
        $event = Event::create(array_merge([
            'title' => ['en' => 'Expo', 'ar' => 'معرض'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'expo-'.uniqid(),
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'منظم'],
            'start_date' => today()->format('Y-m-d'),
            'end_date' => today()->addDays(3)->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
            'entries_per_ticket' => 0,
            'reentry_wait_minutes' => 5,
            'gate_token' => $token,
        ], $attributes));

        TicketType::create([
            'event_id' => $event->id, 'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''], 'price' => 2, 'quantity_available' => 100, 'is_active' => true,
        ]);

        return $event;
    }

    private function booking(array $attributes = [], int $attendees = 1, string $start = '10:00', string $end = '18:00'): Booking
    {
        $event = $attributes['event'] ?? $this->event;
        unset($attributes['event']);
        $date = $attributes['event_date'] ?? today()->format('Y-m-d');
        $slot = TimeSlot::firstOrCreate(
            ['event_id' => $event->id, 'date' => $date, 'start_time' => $start, 'end_time' => $end],
            ['max_attendees' => 50, 'is_active' => true],
        );
        $booking = Booking::create(array_merge([
            'event_id' => $event->id, 'time_slot_id' => $slot->id, 'ticket_type_id' => $event->ticketTypes()->value('id'),
            'event_date' => $date, 'quantity' => $attendees, 'ticket_price' => 2, 'services_price' => 0, 'total_price' => 2,
            'status' => 'confirmed', 'payment_status' => 'paid',
        ], $attributes));

        foreach (range(1, $attendees) as $n) {
            BookingAttendee::create([
                'booking_id' => $booking->id, 'ticket_type_id' => $booking->ticket_type_id, 'ticket_price' => 2,
                'first_name' => "Guest {$n}", 'last_name' => 'Test', 'email' => 'g@example.com', 'phone' => '95512928',
            ]);
        }

        return $booking->load('attendees');
    }

    private function scan(string $code, string $token = self::TOKEN)
    {
        return $this->withToken($token)->postJson('/api/gate/scan', ['code' => $code]);
    }

    private function assertDenied(string $reason, string $code): void
    {
        $this->scan($code)->assertForbidden()->assertJson(['allowed' => false, 'reason' => $reason]);
    }

    public function test_unlimited_ticket_re_enters_after_the_wait_and_each_entry_is_logged(): void
    {
        $attendee = $this->booking()->attendees[0];

        $this->scan(strtolower($attendee->ticket_number))->assertOk()->assertJson(['allowed' => true, 'entries' => 1]);
        $firstEntry = $attendee->fresh()->checked_in_at;
        $this->assertTrue($attendee->fresh()->checked_in);

        $this->assertDenied('too_soon', $attendee->ticket_number);

        $this->travel(6)->minutes();
        $this->scan($attendee->ticket_number)->assertOk()->assertJson(['entries' => 2]);
        $this->assertTrue($attendee->fresh()->checked_in_at->equalTo($firstEntry));
    }

    public function test_entry_limit_is_enforced(): void
    {
        $this->event->update(['entries_per_ticket' => 2, 'reentry_wait_minutes' => 0]);
        $code = $this->booking()->attendees[0]->ticket_number;

        $this->scan($code)->assertOk();
        $this->scan($code)->assertOk();
        $this->assertDenied('limit_reached', $code);
    }

    public function test_gate_refuses_bad_tokens_and_tickets(): void
    {
        $valid = $this->booking()->attendees[0]->ticket_number;
        $this->scan($valid, 'wrong')->assertUnauthorized();
        $this->scan($valid, '')->assertUnauthorized();

        $other = $this->makeEvent('another-token-another-token-another-token');
        $this->assertDenied('not_found', $this->booking(['event' => $other])->attendees[0]->ticket_number);
        $this->assertDenied('not_found', 'TKT-NOPE');
        foreach (['pending', 'cancelled', 'refunded'] as $status) {
            $this->assertDenied('not_confirmed', $this->booking(['status' => $status])->attendees[0]->ticket_number);
        }
        $this->assertDenied('wrong_date', $this->booking(['event_date' => today()->addDay()->format('Y-m-d')])->attendees[0]->ticket_number);
        $this->assertDenied('wrong_date', $this->booking(['event_date' => today()->subDay()->format('Y-m-d')])->attendees[0]->ticket_number);
        $this->assertSame(0, TicketEntry::count());
    }

    public function test_overnight_ticket_works_until_its_slot_ends(): void
    {
        $code = $this->booking(start: '22:00', end: '02:00')->attendees[0]->ticket_number;

        $this->travelTo(today()->addDay()->setTime(1, 0));
        $this->scan($code)->assertOk();

        $this->travelTo(today()->setTime(2, 0));
        $this->assertDenied('wrong_date', $code);
    }

    public function test_old_booking_code_opens_only_for_a_single_ticket_booking(): void
    {
        $this->scan($this->booking()->booking_reference)->assertOk();
        $this->assertDenied('shared_code', $this->booking(attendees: 2)->booking_reference);
    }

    public function test_staff_check_in_counts_as_an_entry_and_undo_removes_the_last_one(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->event->update(['entries_per_ticket' => 2]);
        $booking = $this->booking(attendees: 2);
        [$first, $second] = $booking->attendees->all();

        $page = Livewire::test(AttendeeCheckIn::class)
            ->set('data.code', $first->ticket_number)
            ->call('search')
            ->call('checkInAll');
        $this->assertSame(2, $booking->entries()->count());

        // Staff may re-admit straight away, but not past the limit.
        $page->call('addEntry', $first->id)->call('addEntry', $first->id);
        $this->assertSame(2, $first->entries()->count());

        $page->call('toggleAttendee', $first->id);
        $this->assertSame(1, $first->entries()->count());
        $this->assertTrue($first->fresh()->checked_in);

        $page->call('toggleAttendee', $first->id);
        $this->assertFalse($first->fresh()->checked_in);
        $this->assertSame(1, $second->entries()->count());
    }

    public function test_event_progress_block_can_be_hidden_in_general_settings(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        BookingSetting::clearCache();
        $code = $this->booking(attendees: 2)->booking_reference;
        $scan = fn () => Livewire::test(AttendeeCheckIn::class)->set('data.code', $code)->call('search');

        $scan()->assertSee(__('attendee_check_in.event_progress.label'));

        Livewire::test(GeneralSettings::class)
            ->assertSet('data.checkin_show_event_progress', true)
            ->set('data.checkin_show_event_progress', false)
            ->call('save')
            ->assertHasNoFormErrors();

        Livewire::test(GeneralSettings::class)->assertSet('data.checkin_show_event_progress', false);
        $scan()
            ->assertSet('booking.booking_reference', $code)
            ->assertSet('eventStats', null)
            ->assertDontSee(__('attendee_check_in.event_progress.label'));
    }

    public function test_reports_show_total_entries(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->event->update(['reentry_wait_minutes' => 0]);
        $attendee = $this->booking(attendees: 2)->attendees[0];
        foreach (range(1, 3) as $ignored) {
            $this->scan($attendee->ticket_number)->assertOk();
        }

        $report = Livewire::test(Reports::class)->assertSee(__('reports.stats.total_entries'))->instance()->getReportData();
        $this->assertSame(3, $report['totalEntries']);
        $this->assertSame(3, $report['byEvent'][0]['entries']);

        $visitors = Livewire::test(VisitorReport::class)->assertSee(__('visitor_report.stats.total_entries'))->instance()->getReportData();
        $this->assertSame(3, $visitors['totalEntries']);
        $this->assertSame(2, $visitors['totalVisitors']);

        Livewire::test(BookingOverviewWidget::class)->assertSee(__('widgets.booking_overview.total_entries'))
            ->assertSee(__('widgets.booking_overview.entries_today', ['count' => 3]));

        $this->assertSame(3, EventInsightsReport::build($this->event, now()->subDay(), now())['totalEntries']);
    }

    public function test_admin_saves_gate_settings_and_the_token_stays_out_of_the_api(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));

        Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
            ->assertFormSet(['gate_token' => self::TOKEN])
            ->fillForm(['entries_per_ticket' => 3, 'gate_token' => 'short'])
            ->call('save')
            ->assertHasFormErrors(['gate_token'])
            ->fillForm(['gate_token' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(3, $this->event->fresh()->entries_per_ticket);
        $this->assertNull($this->event->fresh()->gate_token);
        $this->assertArrayNotHasKey('gate_token', $this->event->toArray());
    }

    public function test_today_widget_and_multi_entry_report(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->event->update(['reentry_wait_minutes' => 0]);
        [$repeat, $once] = $this->booking(attendees: 2)->attendees->all();
        $absent = $this->booking()->attendees[0];
        foreach (range(1, 3) as $ignored) {
            $this->scan($repeat->ticket_number)->assertOk();
        }
        $this->scan($once->ticket_number)->assertOk();
        $this->makeEvent('tomorrow-token-tomorrow-token-tomorrow-01', ['title' => ['en' => 'Later', 'ar' => 'لاحقا'], 'start_date' => today()->addDay()]);

        // Today's card: 4 entries, 2 of 3 ticket holders came in, 1 came back.
        $stats = Livewire::test(TodayEntriesWidget::class)->instance()->todayStats();
        $this->assertSame([['entries' => 4, 'holders' => 3, 'came_in' => 2, 'returned' => 1]], $stats->map(fn ($s) => array_diff_key($s, ['event' => 0, 'hourly' => 0]))->all());

        // The report lists only tickets that entered more than once by default.
        $report = Livewire::test(GateEntriesReport::class)
            ->assertCanSeeTableRecords([$repeat])
            ->assertCanNotSeeTableRecords([$once, $absent])
            ->assertSee(__('gate_entries.stats.multi_entry'));
        $this->assertSame(['entries' => 4, 'came_in' => 2, 'multi_entry' => 1, 'average' => 2.0, 'peak_hour' => '12:00'], $report->instance()->summary());

        $report->callAction('downloadCsv')->assertFileDownloaded();
    }

    public function test_today_widget_requires_its_permission(): void
    {
        $this->booking();
        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user);
        $this->assertFalse(TodayEntriesWidget::canView());

        $user->givePermissionTo(Permission::findOrCreate('View:TodayEntriesWidget', 'web'));
        $this->assertTrue(TodayEntriesWidget::canView());
    }

    public function test_migration_gives_super_admin_the_gate_entry_permissions(): void
    {
        $this->booking();
        Permission::findOrCreate('View:BookingOverviewWidget', 'web'); // an install that already ran shield:generate
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        (require database_path('migrations/2026_12_17_000001_create_gate_entries_permissions.php'))->up();

        $this->actingAs($user);
        $this->assertTrue(TodayEntriesWidget::canView());
        $this->assertTrue(GateEntriesReport::canAccess());
    }
}
