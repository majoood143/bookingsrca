<?php

namespace Tests\Feature;

use App\Filament\Resources\LuckyDrawResource\Pages\CreateLuckyDraw;
use App\Filament\Resources\LuckyDrawResource\Pages\ListLuckyDraws;
use App\Filament\Resources\LuckyDrawResource\Pages\RunLuckyDraw;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\LuckyDraw;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LuckyDrawTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private TimeSlot $slot;

    private TicketType $ticketType;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->event = $this->makeEvent('draw-event');
        $this->slot = TimeSlot::create([
            'event_id' => $this->event->id, 'date' => '2026-12-05',
            'start_time' => '10:00', 'end_time' => '11:00', 'max_attendees' => 50, 'is_active' => true,
        ]);
        $this->ticketType = TicketType::create([
            'event_id' => $this->event->id, 'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''], 'price' => 5, 'quantity_available' => 100, 'is_active' => true,
        ]);
    }

    private function makeEvent(string $slug): Event
    {
        return Event::create([
            'title' => ['en' => 'Event', 'ar' => 'فعالية'], 'description' => ['en' => 'd', 'ar' => 'و'],
            'slug' => $slug, 'location' => ['en' => 'V', 'ar' => 'م'], 'organizer' => 'Org',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'status' => 'published', 'max_attendees' => 1000,
        ]);
    }

    private function attendee(string $name, bool $checkedIn = true, string $status = 'confirmed', string $date = '2026-12-05', ?Event $event = null, ?string $phone = null): BookingAttendee
    {
        $booking = Booking::create([
            'event_id' => ($event ?? $this->event)->id, 'time_slot_id' => $this->slot->id,
            'ticket_type_id' => $this->ticketType->id, 'event_date' => $date, 'quantity' => 1,
            'ticket_price' => 5, 'services_price' => 0, 'total_price' => 5, 'source' => 'online',
            'status' => $status, 'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);

        $attendee = BookingAttendee::create([
            'booking_id' => $booking->id, 'ticket_type_id' => $this->ticketType->id, 'ticket_price' => 5,
            'first_name' => $name, 'last_name' => 'Test', 'email' => 'v@example.com', 'phone' => $phone ?? '9551'.(2928 + BookingAttendee::count()),
        ]);
        $attendee->setCheckedIn($checkedIn);

        return $attendee;
    }

    private function draw(array $prizes = ['iPad', 'Watch'], bool $withEvent = true): LuckyDraw
    {
        return LuckyDraw::create([
            'title' => 'Friday draw', 'event_id' => $withEvent ? $this->event->id : null,
            'draw_date' => '2026-12-05', 'prizes' => $prizes,
        ]);
    }

    public function test_only_checked_in_attendees_of_that_day_and_event_enter(): void
    {
        $in = $this->attendee('In');
        $this->attendee('NotCheckedIn', checkedIn: false);
        $this->attendee('Cancelled', status: 'cancelled');
        $this->attendee('OtherDay', date: '2026-12-06');
        $other = $this->attendee('OtherEvent', event: $this->makeEvent('other'));

        $this->assertEqualsCanonicalizing([$in->id], $this->draw()->entries()->pluck('booking_attendees.id')->all());
        $this->assertEqualsCanonicalizing([$in->id, $other->id], $this->draw(withEvent: false)->entries()->pluck('booking_attendees.id')->all());
    }

    public function test_a_date_range_takes_every_ticket_from_the_first_to_the_last_day(): void
    {
        $this->withoutVite();
        $this->attendee('Before', date: '2026-12-04');
        $in = [
            $this->attendee('First', phone: '95510000')->id,
            $this->attendee('Again', date: '2026-12-06', phone: '95510000')->id,
            $this->attendee('Last', date: '2026-12-07')->id,
        ];
        $this->attendee('After', date: '2026-12-08');
        $draw = $this->draw();
        $draw->update(['draw_date_to' => '2026-12-07']);

        $this->assertEqualsCanonicalizing($in, $draw->entries()->pluck('booking_attendees.id')->all());
        $this->get($draw->screenUrl())->assertOk()->assertSee($draw->datesLabel('l j F Y'));

        app()->setLocale('en');
        $this->assertSame('5 Dec 2026 – 7 Dec 2026', $draw->datesLabel('j M Y'));
        $this->assertSame('5 Dec 2026', $this->draw()->datesLabel('j M Y'));
    }

    public function test_a_mobile_number_wins_only_once_but_visitors_without_one_stay_in(): void
    {
        $winner = $this->attendee('Winner', phone: '95510000');
        $this->attendee('SamePhone', phone: '+968 9551 0000');
        $other = $this->attendee('Other');
        $noPhone = $this->attendee('NoPhone');
        $noPhone->update(['phone' => null]);
        $noPhoneWinner = $this->attendee('NoPhoneWinner');
        $noPhoneWinner->update(['phone' => null]);

        $draw = $this->draw();
        $draw->winners()->create(['booking_attendee_id' => $noPhoneWinner->id, 'prize' => 'iPad']);
        $this->assertSame(4, $draw->entries()->count());

        $draw->winners()->create(['booking_attendee_id' => $winner->id, 'prize' => 'Watch']);
        $this->assertEqualsCanonicalizing([$other->id, $noPhone->id], $draw->entries()->pluck('booking_attendees.id')->all());
    }

    public function test_each_stop_awards_the_next_prize_to_someone_not_yet_drawn(): void
    {
        $a = $this->attendee('A');
        $b = $this->attendee('B');
        $draw = $this->draw();

        $draw->start();
        $first = $draw->stop();
        $this->assertSame('iPad', $first->prize);
        $this->assertSame('Watch', $draw->fresh()->currentPrize());

        $draw->start();
        $second = $draw->stop();
        $this->assertSame('Watch', $second->prize);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], [$first->booking_attendee_id, $second->booking_attendee_id]);

        $this->assertNull($draw->fresh()->currentPrize());
        $this->expectException(\RuntimeException::class);
        $draw->fresh()->start();
    }

    public function test_stop_without_start_does_nothing(): void
    {
        $this->attendee('A');
        $draw = $this->draw();

        $this->assertNull($draw->stop());
        $this->assertSame(0, $draw->winners()->count());
    }

    public function test_removed_winner_reopens_the_prize_and_cannot_win_again(): void
    {
        $a = $this->attendee('A');
        $b = $this->attendee('B');
        $draw = $this->draw(['iPad']);

        $draw->start();
        $first = $draw->stop();
        $draw->fresh()->removeWinner($first);

        $this->assertSame('iPad', $draw->fresh()->currentPrize());
        $this->assertSame(1, $draw->fresh()->entries()->count());

        $draw->fresh()->start();
        $second = $draw->fresh()->stop();
        $this->assertSame($first->booking_attendee_id === $a->id ? $b->id : $a->id, $second->booking_attendee_id);
        $this->assertSame('iPad', $second->prize);
        $this->assertSame(1, $draw->activeWinners()->count());
    }

    public function test_screen_feed_masks_phones_and_needs_the_token(): void
    {
        $this->attendee('Amal');
        $draw = $this->draw();
        $draw->start();
        $draw->stop();

        $this->getJson(route('lucky-draw.state', $draw->public_token))
            ->assertOk()
            ->assertJsonPath('phase', 'winner')
            ->assertJsonPath('winner.name', 'Amal Test')
            ->assertJsonPath('winner.phone', '955**928')
            ->assertDontSee('95512928');

        $this->getJson(route('lucky-draw.names', $draw->public_token))->assertOk()->assertDontSee('95512928');
        $this->get('/draw/not-a-token')->assertNotFound();
    }

    public function test_screen_feed_says_whether_to_show_the_entry_count(): void
    {
        $draw = $this->draw();
        $this->getJson(route('lucky-draw.state', $draw->public_token))->assertJsonPath('show_entries', true);

        $draw->update(['show_entries' => false]);
        $this->getJson(route('lucky-draw.state', $draw->public_token))->assertJsonPath('show_entries', false);
    }

    public function test_tv_screen_renders(): void
    {
        $this->withoutVite();
        $draw = $this->draw();

        $this->get($draw->screenUrl())->assertOk()->assertSee('Friday draw')->assertSee('noindex', false);
    }

    public function test_tv_screen_uses_the_site_brand_colours_and_only_hex_values(): void
    {
        $this->withoutVite();
        BookingSetting::set('primary_color', '#123abc');
        BookingSetting::set('secondary_color', 'red;}</style><script>alert(1)</script>');

        $this->get($this->draw()->screenUrl())
            ->assertOk()
            ->assertSee('--brand: #123abc', false)
            ->assertSee('--brand-hi: #0da74c', false)
            ->assertDontSee('alert(1)', false);
    }

    public function test_tv_screen_plays_the_applause_uploaded_in_settings(): void
    {
        $this->withoutVite();

        $this->get($this->draw()->screenUrl())->assertSee('\/sounds\/applause.mp3', false);

        BookingSetting::set('lucky_draw_applause', 'branding/cheer.mp3');
        $this->get($this->draw()->screenUrl())->assertSee('branding\/cheer.mp3', false);
    }

    private function admin(array $abilities): User
    {
        $role = Role::findOrCreate('lucky_draw_test', 'web');
        foreach ($abilities as $ability) {
            $role->givePermissionTo(Permission::findOrCreate("{$ability}:LuckyDraw", 'web'));
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_operator_runs_a_draw_from_the_control_page(): void
    {
        $this->withoutVite();
        $this->attendee('Amal');
        $draw = $this->draw(['iPad']);
        $this->actingAs($this->admin(['ViewAny', 'View', 'Create', 'Update']));

        Livewire::test(ListLuckyDraws::class)->assertOk()->assertCanSeeTableRecords([$draw]);

        Livewire::test(CreateLuckyDraw::class)
            ->fillForm(['title' => 'Saturday', 'draw_date' => '2026-12-06', 'draw_date_to' => '2026-12-05', 'prizes' => [['prize' => 'Bike'], ['prize' => 'Watch']]])
            ->call('create')
            ->assertHasFormErrors(['draw_date_to'])
            ->fillForm(['draw_date_to' => '2026-12-08'])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame('2026-12-08', LuckyDraw::where('title', 'Saturday')->first()->draw_date_to->toDateString());
        $this->assertSame(['Bike', 'Watch'], LuckyDraw::where('title', 'Saturday')->first()->prizes);

        $page = Livewire::test(RunLuckyDraw::class, ['record' => $draw->getRouteKey()])->assertOk()->assertSee('iPad');
        $page->call('toggle');
        $this->assertSame(LuckyDraw::PHASE_ROLLING, $draw->fresh()->screen['phase']);
        $page->call('toggle')->assertSee('Amal Test')->assertSee('+96895512928');

        $winner = $draw->winners()->first();
        $page->call('removeWinner', $winner->id);
        $this->assertNotNull($winner->fresh()->removed_at);
    }

    public function test_viewer_without_update_permission_cannot_control_the_screen(): void
    {
        $this->withoutVite();
        $this->attendee('Amal');
        $draw = $this->draw();
        $this->actingAs($this->admin(['ViewAny', 'View']));

        Livewire::test(RunLuckyDraw::class, ['record' => $draw->getRouteKey()])->call('start')->assertForbidden();
        $this->assertSame(LuckyDraw::PHASE_IDLE, $draw->fresh()->screen['phase']);
    }
}
