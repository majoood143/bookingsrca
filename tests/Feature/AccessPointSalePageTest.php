<?php

namespace Tests\Feature;

use App\Filament\Pages\AccessPointSale;
use App\Jobs\GenerateAttendeeTicketAssets;
use App\Jobs\SendBookingTickets;
use App\Jobs\SendTicketMessage;
use App\Mail\AllTickets;
use App\Models\AccessPoint;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\EventFieldVisibilitySetting;
use App\Models\PrintJob;
use App\Models\TicketEntry;
use App\Models\User;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Messaging\MessageResult;
use App\Services\Printing\ThermalPrintService;
use App\Support\QrCode;
use Filament\Facades\Filament;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Concerns\MakesAccessPointSales;
use Tests\TestCase;

// The full-screen page staff sell from.
class AccessPointSalePageTest extends TestCase
{
    use MakesAccessPointSales, RefreshDatabase;

    private User $ahmed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSale();
        BookingSetting::clearCache();
        BookingSetting::set('ticket_message_enabled', 'true');
        BookingSetting::set('otp_sms_fallback_enabled', 'true');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->ahmed = $this->staff('Ahmed', 'View:AccessPointSale'));
    }

    private function page(): Testable
    {
        return Livewire::test(AccessPointSale::class);
    }

    private function pageWithTicket(): Testable
    {
        return $this->page()->call('changeQuantity', $this->adult->id, 1);
    }

    private function withPrinter(): void
    {
        BookingSetting::set('printer.enabled', 'true');
        $this->gate->update(['has_printer' => true]);
    }

    public function test_access(): void
    {
        $this->get(AccessPointSale::getUrl())->assertOk()->assertSee('Gate 1');

        $this->actingAs($this->staff('Other'));
        $this->get(AccessPointSale::getUrl())->assertForbidden();
    }

    public function test_opens_ready_to_sell(): void
    {
        $this->page()
            ->assertSet('accessPointId', $this->gate->id)
            ->assertSet('eventId', $this->event->id)
            ->assertSet('date', today()->format('Y-m-d'))
            ->assertSet('slotId', $this->slot->id)
            ->assertSee('Adult')->assertSee('Guide');
    }

    public function test_a_dates_only_event_has_no_time_list(): void
    {
        $this->event->update(['status' => 'draft']);
        $fair = $this->makeSaleEvent('Winter Fair', ['dates_only' => true, 'daily_capacity' => 50]);
        $this->makeTicketType($fair, 'Entry', 2);

        $this->page()
            ->assertSet('eventId', $fair->id)
            ->assertSet('slotId', $fair->timeSlots()->where('date', today()->format('Y-m-d'))->sole()->id)
            ->assertDontSee('data-slots', false);
    }

    public function test_staff_see_who_a_special_day_is_for(): void
    {
        $this->event->update(['special_days' => [['type' => 'females', 'dates' => [today()->format('Y-m-d')]]]]);
        $label = __('event.special_days.types.females');

        $this->page()->assertSee($label)
            ->call('chooseDate', today()->addDay()->format('Y-m-d'))->assertDontSee($label);
    }

    public function test_each_day_sells_its_own_tickets(): void
    {
        $this->event->update(['special_days' => [['type' => 'females', 'dates' => [today()->addDay()->format('Y-m-d')]]]]);
        $this->adult->update(['day_types' => ['normal']]);
        $ladies = $this->makeTicketType($this->event, 'Ladies pass', 3);
        $ladies->update(['day_types' => ['females']]);

        $this->pageWithTicket()->assertDontSee('Ladies pass')
            ->call('chooseDate', today()->addDay()->format('Y-m-d'))
            ->assertSee('Ladies pass')
            ->assertSet('quantities', []);
    }

    public function test_several_access_points_ask_which_one(): void
    {
        $second = AccessPoint::create(['name' => ['en' => 'Gate 2', 'ar' => '2']]);

        $this->page()->assertSet('accessPointId', null)->assertSee('Gate 2')
            ->call('chooseAccessPoint', $second->id)->assertSet('accessPointId', $second->id);
        // Remembered for this session.
        $this->page()->assertSet('accessPointId', $second->id);
    }

    public function test_cash_sale_from_the_screen(): void
    {
        $page = $this->page()
            ->call('changeQuantity', $this->adult->id, 1)
            ->call('changeQuantity', $this->adult->id, 1)
            ->call('changeService', $this->guide->id, 1)
            ->assertSee('34.000');
        $token = $page->get('saleToken');

        $page->call('confirm');

        $booking = Booking::sole();
        $this->assertSame(['34.000', 2, $this->gate->id], [$booking->total_price, $booking->quantity, $booking->access_point_id]);
        $this->assertSame(['Walk-in customer', 'Walk-in customer'], $booking->attendees->pluck('first_name')->all());
        $page->assertSet('bookingId', $booking->id)->assertSee($booking->booking_reference);

        $page->call('nextCustomer')
            ->assertSet('bookingId', null)->assertSet('quantities', [])->assertSet('services', [])
            ->assertSet('eventId', $this->event->id)->assertSet('slotId', $this->slot->id);
        $this->assertNotSame($token, $page->get('saleToken'));
    }

    public function test_my_totals_follow_the_sale(): void
    {
        $this->pageWithTicket()->call('confirm')->assertSet('myMoney', ['cash' => 15.0, 'visa' => 0.0]);
    }

    public function test_missing_says_what_to_fix(): void
    {
        $page = $this->page();
        $missing = fn () => $page->instance()->missing();

        $this->assertSame('ticket', $missing());
        $page->call('changeQuantity', $this->adult->id, 1);
        $this->assertNull($missing());

        $page->set('cashReceived', '10');
        $this->assertSame('cash_received', $missing());
        $page->set('cashReceived', '20');
        $this->assertNull($missing());

        $page->set('method', 'split')->set('cashReceived', '');
        $this->assertSame('split', $missing());
        $page->set('cashPart', '5');
        $this->assertSame('reference', $missing());
        $page->set('reference', '482913');
        $this->assertNull($missing());

        $page->set('channels.message', true);
        $this->assertSame('phone', $missing());
        $page->set('customer.phone', '91234567')->set('channels.email', true);
        $this->assertSame('email', $missing());
        $page->set('customer.email', 'sara@example.com');
        $this->assertNull($missing());

        $page->set('reference', ' ')->call('confirm');
        $this->assertSame(0, Booking::count());
    }

    public function test_visa_sells_without_a_reference_when_the_setting_is_off(): void
    {
        $this->pageWithTicket()->set('method', 'visa')->assertDontSee(__('access_point.sale.reference_optional'));

        BookingSetting::set('visa_reference_required', 'false');
        $page = $this->pageWithTicket()->set('method', 'visa')->assertSee(__('access_point.sale.reference_optional'));
        $this->assertNull($page->instance()->missing());

        $page->call('confirm')->assertHasNoErrors();
        $this->assertSame(1, Booking::count());
    }

    public function test_a_phone_selects_whatsapp_and_is_saved_in_one_spelling(): void
    {
        $page = $this->pageWithTicket()->assertSet('channels.message', false)
            ->set('customer.phone', '9123 4567')->assertSet('channels.message', true);

        $page->set('customer.phone', '123')->call('confirm')->assertHasErrors('customer.phone');
        $this->assertSame(0, Booking::count());

        $page->set('customer.phone', '9123 4567')->set('customer.name', 'Sara')->call('confirm')->assertHasNoErrors();
        $this->assertSame(['Sara', '96891234567'], [Booking::sole()->attendees[0]->first_name, Booking::sole()->attendees[0]->phone]);
    }

    public function test_repeated_reference_warns_but_confirms(): void
    {
        $visa = fn () => $this->pageWithTicket()->set('method', 'visa')->set('reference', '482913');
        $visa()->call('confirm');
        $first = Booking::sole();

        $visa()->assertSee($first->booking_reference)->call('confirm');
        $this->assertSame(2, Booking::count());
    }

    public function test_required_event_fields_are_asked(): void
    {
        $this->pageWithTicket()->call('confirm')->assertHasNoErrors();

        $settings = EventFieldVisibilitySetting::create(['event_id' => $this->event->id, 'kiosk_override_enabled' => true, 'kiosk_show_phone' => true, 'kiosk_require_phone' => true]);
        $this->assertSame('phone', $this->pageWithTicket()->instance()->missing());

        $settings->update([
            'kiosk_require_phone' => false, 'kiosk_require_email' => false, 'kiosk_require_gender' => false, 'kiosk_require_identity_number' => false,
            'kiosk_show_nationality' => true, 'kiosk_require_nationality' => true,
        ]);
        $page = $this->pageWithTicket()->call('confirm')->assertHasErrors('personal.0.nationality');
        $this->assertSame(1, Booking::count());

        $page->set('personal.0.nationality', 'OM')->call('confirm')->assertHasNoErrors();
        $this->assertSame('OM', Booking::latest('id')->first()->attendees[0]->nationality);
    }

    public function test_oversell_is_checked_on_the_server(): void
    {
        $this->slot->update(['max_attendees' => 1]);
        $two = fn () => $this->pageWithTicket()->call('changeQuantity', $this->adult->id, 1);

        $two()->call('confirm', true)->assertSet('canSellAnyway', false);
        $this->assertSame(0, Booking::count());

        $this->actingAs($this->staff('Supervisor', 'View:AccessPointSale', 'Oversell:Booking'));
        $two()->call('confirm')->assertSet('canSellAnyway', true)->call('confirm', true);
        $this->assertSame(1, Booking::count());
    }

    public function test_check_in_now(): void
    {
        $page = $this->pageWithTicket()->call('changeQuantity', $this->adult->id, 1)->set('checkIn', true)->call('confirm');
        $page->call('runAfterSale')->assertSet('results.check_in', 'done');
        // Asking again admits nobody twice.
        $page->call('runAfterSale');
        $this->assertSame(2, TicketEntry::count());

        $tomorrow = $this->makeSlot($this->event, ['date' => today()->addDay()->format('Y-m-d')]);
        $later = $this->page()->call('chooseDate', today()->addDay()->format('Y-m-d'))->assertSet('slotId', $tomorrow->id)
            ->call('changeQuantity', $this->adult->id, 1)->set('checkIn', true)->call('confirm')->call('runAfterSale');
        $later->call('checkInAttendee', Booking::latest('id')->first()->attendees[0]->id);
        $this->assertSame(2, TicketEntry::count());
    }

    public function test_checking_in_one_person(): void
    {
        $page = $this->pageWithTicket()->call('changeQuantity', $this->adult->id, 1)->set('checkIn', false)->call('confirm')->call('runAfterSale');
        $this->assertSame(0, TicketEntry::count());

        [$first, $second] = Booking::sole()->attendees;
        $page->call('checkInAttendee', $second->id);

        $this->assertSame([false, true], [(bool) $first->fresh()->checked_in, (bool) $second->fresh()->checked_in]);
    }

    public function test_prints_once_at_this_gate(): void
    {
        $this->withPrinter();
        $this->mock(ThermalPrintService::class)->shouldReceive('enqueueAttendeeTickets')->once()
            ->withArgs(fn (Booking $booking, ?int $accessPointId) => $booking->is(Booking::sole()) && $accessPointId === $this->gate->id)
            ->andReturn(new PrintJob);

        $this->pageWithTicket()->set('print', true)->call('confirm')
            ->call('runAfterSale')->assertSet('results.print', 'done')->call('runAfterSale');
    }

    public function test_the_sales_screen_prints_by_itself_without_the_agent(): void
    {
        $this->gate->update(['has_printer' => true, 'browser_print' => true]);

        $page = $this->pageWithTicket()->call('changeQuantity', $this->adult->id, 1)->assertSet('print', true)->call('confirm')
            ->call('runAfterSale')->assertSet('results.print', 'done');

        $booking = Booking::sole();
        $allTickets = fn (string $event, array $params) => count($params['documents']) === 1 && substr_count($params['documents'][0], '<div class="ticket">') === 2
            && $booking->attendees->every(fn ($attendee) => str_contains($params['documents'][0], $attendee->ticket_number));
        $page->assertDispatched('print-tickets', $allTickets);

        // Once per sale, and again only when asked.
        $page->call('runAfterSale')->assertNotDispatched('print-tickets');
        $page->call('reprint', $booking->id)->assertDispatched('print-tickets', $allTickets);
        $this->assertSame(0, PrintJob::count());
    }

    public function test_every_printed_ticket_has_its_own_qr_and_barcode(): void
    {
        $this->pageWithTicket()->call('changeQuantity', $this->adult->id, 1)->call('confirm');
        $booking = Booking::sole();

        $html = app(ThermalPrintService::class)->attendeeTicketsHtml($booking, $booking->attendees);

        $this->assertNull($this->event->gate_token);
        $this->assertCount(2, $booking->attendees->map->getBarcodeBase64()->unique());
        foreach ($booking->attendees as $attendee) {
            $this->assertStringContainsString($attendee->getBarcodeBase64(), $html);
            $this->assertStringContainsString(QrCode::dataUri($attendee->ticket_number, 260), $html);
        }
        $this->assertSame(2, substr_count($html, $booking->booking_reference));
    }

    public function test_an_access_point_sets_the_defaults_copies_and_receipt(): void
    {
        $this->gate->update(['has_printer' => true, 'browser_print' => true, 'print_by_default' => false, 'check_in_by_default' => false]);
        $this->page()->assertSet('print', false)->assertSet('checkIn', false);

        $this->gate->update(['print_by_default' => true, 'ticket_copies' => 2, 'print_receipt' => true]);
        $this->pageWithTicket()->assertSet('print', true)->call('confirm')->call('runAfterSale')
            ->assertDispatched('print-tickets', fn (string $event, array $params) => count($params['documents']) === 2
                && substr_count($params['documents'][0], '<div class="ticket">') === 2
                && str_contains($params['documents'][1], __('booking.receipt.receipt_number')));
    }

    public function test_the_agent_gets_the_copies_and_the_receipt(): void
    {
        $this->withPrinter();
        $this->gate->update(['ticket_copies' => 3, 'print_receipt' => true]);
        $printing = $this->mock(ThermalPrintService::class);
        $printing->shouldReceive('enqueueAttendeeTickets')->once()->withArgs(fn ($booking, $point, $copies) => $point === $this->gate->id && $copies === 3)->andReturn(new PrintJob);
        $printing->shouldReceive('enqueueReceipt')->once()->withArgs(fn ($booking, $point) => $point === $this->gate->id)->andReturn(new PrintJob);

        $this->pageWithTicket()->call('confirm')->call('runAfterSale')->assertSet('results.print', 'done');
    }

    public function test_a_failed_print_keeps_the_sale(): void
    {
        $this->withPrinter();
        $this->mock(ThermalPrintService::class)->shouldReceive('enqueueAttendeeTickets')->twice()
            ->andThrow(new RuntimeException('no chrome'));

        $this->pageWithTicket()->set('print', true)->call('confirm')->call('runAfterSale')
            ->assertSet('results.print', 'failed')->assertSee(__('access_point.sale.print_again'))
            ->call('printTickets')->assertSet('results.print', 'failed');

        $this->assertSame(Booking::STATUS_CONFIRMED, Booking::sole()->status);
    }

    public function test_switched_off_access_point_stops_sales(): void
    {
        $page = $this->pageWithTicket();
        $this->gate->update(['is_active' => false]);

        $page->call('confirm')->assertSet('accessPointId', null)->assertSee(__('access_point.errors.inactive_point'));
        $this->assertSame(0, Booking::count());
    }

    public function test_page_left_open_overnight(): void
    {
        $page = $this->pageWithTicket();
        $this->travelTo(now()->addDay());
        $new = $this->makeSlot($this->event, ['date' => today()->format('Y-m-d')]);

        $page->call('confirm')->assertSee(__('access_point.errors.slot_closed'))
            ->assertSet('date', today()->format('Y-m-d'))->assertSet('slotId', $new->id);
        $this->assertSame(0, Booking::count());
    }

    public function test_a_price_change_is_shown_before_it_is_charged(): void
    {
        $page = $this->pageWithTicket()->assertSee('15.000');
        $this->adult->update(['price' => 16]);

        $page->call('confirm')->assertSee('16.000');
        $this->assertSame(0, Booking::count());

        $page->call('confirm');
        $this->assertSame('16.000', Booking::sole()->total_price);
    }

    #[DataProvider('foreignChoices')]
    public function test_ids_from_the_browser_are_not_trusted(string $property, string $kind): void
    {
        $other = $this->makeSaleEvent('Other');
        $id = $kind === 'type' ? $this->makeTicketType($other, 'Cheap', 0.1)->id : $this->makeService($other, 0.1)->id;

        $this->pageWithTicket()->set($property, [$id => 1])->call('confirm');

        $this->assertSame(0, Booking::whereHas('attendees', fn ($q) => $q->where('ticket_type_id', $kind === 'type' ? $id : 0))->count());
        $this->assertSame(0, Booking::whereHas('extraServices', fn ($q) => $q->where('event_id', $other->id))->count());
    }

    public static function foreignChoices(): array
    {
        return ['ticket type' => ['quantities', 'type'], 'service' => ['services', 'service']];
    }

    public function test_the_screen_works_in_arabic(): void
    {
        $this->page()->call('switchLanguage', 'ar')->assertSee('نقدي اليوم')->assertSee('البوابة 1');
        $this->assertSame('ar', session('locale'));
    }

    // ── Recent sales ────────────────────────────────────────────────────────

    /** Sells one ticket as $user and leaves $user signed in. */
    private function soldBy(User $user, array $customer = []): Booking
    {
        $this->actingAs($user);
        $page = $this->pageWithTicket();
        foreach ($customer as $field => $value) {
            $page->set("customer.{$field}", $value);
        }
        $page->call('confirm');

        return Booking::latest('id')->first();
    }

    private function recent(): Testable
    {
        return $this->page()->set('recent', true);
    }

    public function test_staff_see_only_their_own_sales_today(): void
    {
        $old = $this->soldBy($this->ahmed);
        $old->forceFill(['created_at' => now()->subDay()])->save();
        $other = $this->soldBy($this->staff('Sara', 'View:AccessPointSale'));
        $office = $this->soldBy($this->ahmed);
        $office->update(['source' => 'admin']);
        $mine = $this->soldBy($this->ahmed);

        $this->recent()->assertSee($mine->booking_reference)
            ->assertDontSee($other->booking_reference)->assertDontSee($old->booking_reference)->assertDontSee($office->booking_reference);
    }

    public function test_supervisor_sees_all_sales_at_the_point(): void
    {
        $here = $this->soldBy($this->ahmed);
        $elsewhere = $this->soldBy($this->ahmed);
        $elsewhere->update(['access_point_id' => AccessPoint::create(['name' => ['en' => 'Gate 2', 'ar' => 'البوابة 2'], 'is_active' => false])->id]);

        $this->actingAs($this->staff('Boss', 'View:AccessPointSale', 'Refund:Booking'));
        $this->recent()->assertSee($here->booking_reference)->assertSee('Ahmed')->assertDontSee($elsewhere->booking_reference);
    }

    #[DataProvider('saleActions')]
    public function test_cannot_act_on_a_sale_outside_the_list(string $method, array $arguments): void
    {
        $this->withPrinter();
        $other = $this->soldBy($this->staff('Sara', 'View:AccessPointSale'), ['phone' => '91234567']);
        Queue::fake();
        $this->mock(ThermalPrintService::class)->shouldNotReceive('enqueueAttendeeTickets');

        $this->actingAs($this->ahmed);
        $this->recent()->call($method, $other->id, ...$arguments)->assertNotFound();

        $this->assertSame('96891234567', $other->fresh()->attendees[0]->phone);
        Queue::assertNothingPushed();
    }

    public static function saleActions(): array
    {
        return [
            'reprint' => ['reprint', []],
            'resend' => ['resend', [['message']]],
            'correct' => ['updateCustomer', [['name' => 'X', 'phone' => '99887766', 'email' => '']]],
        ];
    }

    public function test_correcting_a_phone_then_resending(): void
    {
        $this->actingAs($this->ahmed);
        $this->pageWithTicket()->call('changeQuantity', $this->adult->id, 1)->set('customer.phone', '91234567')->call('confirm');
        $booking = Booking::sole();
        $booking->attendees()->update(['pdf_path' => 'tickets/old.pdf']);

        $page = $this->recent()->call('updateCustomer', $booking->id, ['name' => 'Salim', 'phone' => 'abc', 'email' => ''])
            ->assertHasErrors("fix.{$booking->id}.phone");
        $this->assertSame('96891234567', $booking->fresh()->attendees[0]->phone);

        Queue::fake();
        $page->call('updateCustomer', $booking->id, ['name' => 'Salim', 'phone' => '9988 7766', 'email' => ''])->assertHasNoErrors();
        $tickets = $booking->fresh()->attendees;
        $this->assertSame([['Salim', '96899887766', null], ['Salim', '96899887766', null]], $tickets->map(fn ($t) => [$t->first_name, $t->phone, $t->pdf_path])->all());
        Queue::assertPushed(GenerateAttendeeTicketAssets::class, 2);

        Queue::fake();
        $page->call('resend', $booking->id, ['message', 'email', 'fax']);
        // One chain, carrying the message to the phone above and no email.
        Queue::assertPushedWithChain(GenerateAttendeeTicketAssets::class, [new GenerateAttendeeTicketAssets($tickets[1]->id), new SendTicketMessage($booking->id)]);
        Queue::assertPushed(GenerateAttendeeTicketAssets::class, 1);
    }

    public function test_a_channel_without_an_address_is_not_resent(): void
    {
        $booking = $this->soldBy($this->ahmed);
        Queue::fake();

        $this->recent()->call('resend', $booking->id, ['message', 'email']);

        Queue::assertNothingPushed();
    }

    public function test_recent_sales_come_twenty_at_a_time(): void
    {
        $first = $this->soldBy($this->ahmed);
        for ($i = 0; $i < 20; $i++) {
            $first->replicate(['booking_reference', 'sale_token'])->save();
        }

        $this->recent()->assertDontSee($first->booking_reference)->assertSee(__('access_point.sale.more_sales'))
            ->call('showMoreSales')->assertSee($first->booking_reference)->assertDontSee(__('access_point.sale.more_sales'));
    }

    public function test_a_uae_number_is_shown_with_its_code_and_opens_whatsapp(): void
    {
        $page = $this->pageWithTicket()->set('customer.phone', '0501234567')->assertSee('+971501234567');
        $page->call('confirm')->assertSee('https://wa.me/971501234567?text=', false);

        $this->assertSame('971501234567', Booking::sole()->attendees->first()->phone);
        $this->recent()->assertSee('https://wa.me/971501234567?text=', false);
    }

    public function test_my_cash_moves_with_every_sale(): void
    {
        $page = $this->pageWithTicket()->call('confirm');
        $this->assertSame(15.0, $page->instance()->myMoney['cash']);

        $page->call('nextCustomer')->call('changeQuantity', $this->adult->id, 2)->call('confirm');
        $this->assertSame(45.0, $page->instance()->myMoney['cash']);
    }

    public function test_reprint_uses_the_current_gate(): void
    {
        $booking = $this->soldBy($this->ahmed);
        $second = AccessPoint::create(['name' => ['en' => 'Gate 2', 'ar' => 'البوابة 2'], 'has_printer' => true]);
        $this->withPrinter();
        $this->mock(ThermalPrintService::class)->shouldReceive('enqueueAttendeeTickets')->once()
            ->withArgs(fn (Booking $sold, ?int $accessPointId) => $sold->is($booking) && $accessPointId === $second->id)
            ->andReturn(new PrintJob);

        $this->recent()->call('chooseAccessPoint', $second->id)->call('reprint', $booking->id);
    }

    public function test_refund_needs_permission(): void
    {
        $booking = $this->soldBy($this->ahmed);

        $this->recent()->assertActionHidden('refund', ['booking' => $booking->id])
            ->call('mountAction', 'refund', ['booking' => $booking->id])->call('callMountedAction');
        $this->assertSame(Booking::STATUS_CONFIRMED, $booking->fresh()->status);

        $boss = $this->staff('Boss', 'View:AccessPointSale', 'Refund:Booking');
        $this->actingAs($boss);
        $this->recent()->callAction('refund', ['reason' => 'Ill'], ['booking' => $booking->id]);
        $booking->refresh();
        $this->assertSame([Booking::STATUS_REFUNDED, 'Ill', $boss->id], [$booking->status, $booking->refund_reason, $booking->refunded_by]);

        // A refunded sale cannot be sent, printed or changed again.
        $this->recent()->call('resend', $booking->id, ['message'])->assertNotFound();
    }

    public function test_refunding_twice_changes_stock_once(): void
    {
        $first = $this->soldBy($this->ahmed);
        $this->soldBy($this->ahmed);
        $stale = Booking::find($first->id);

        $first->refund('Ill');
        $this->travel(5)->minutes();
        $this->actingAs($this->staff('Sara'));
        $stale->refund('Again');

        $this->assertSame(1, (int) $this->slot->fresh()->current_bookings);
        $this->assertSame(1, (int) $this->adult->fresh()->quantity_sold);
        $fresh = $first->fresh();
        $this->assertSame(['Ill', $this->ahmed->id], [$fresh->refund_reason, $fresh->refunded_by]);
        $this->assertTrue($fresh->refunded_at->equalTo($first->refunded_at));
        $this->assertSame(Booking::STATUS_REFUNDED, $stale->status);
    }

    // ── From the final review ───────────────────────────────────────────────

    #[DataProvider('typedAmounts')]
    public function test_amounts_are_read_as_they_are_written(string $typed): void
    {
        $this->pageWithTicket()->set('method', 'split')->set('reference', 'R1')->set('cashPart', $typed)->set('cashReceived', '١٠')
            ->assertSee('2.500')->call('confirm');

        $this->assertSame(['cash' => '7.500', 'credit_debit' => '7.500'], Booking::sole()->payments->pluck('amount', 'payment_method')->all());
    }

    public static function typedAmounts(): array
    {
        return [['7.5'], ['7,500'], ['٧٫٥'], ['٧.٥'], ['۷٫۵۰۰']];
    }

    public function test_an_amount_that_cannot_be_read_is_not_guessed(): void
    {
        $page = $this->pageWithTicket()->set('method', 'split')->set('reference', 'R1')->set('cashPart', '7.5.0');
        $this->assertSame('amount', $page->instance()->missing());
        $page->set('cashPart', '7.5')->set('cashReceived', '10 OMR');
        $this->assertSame('amount', $page->instance()->missing());
        $page->call('confirm');
        $this->assertSame(0, Booking::count());
    }

    #[DataProvider('goneChoices')]
    public function test_a_choice_that_went_off_sale_is_explained(string $what, string $call): void
    {
        $page = $this->pageWithTicket()->call('changeService', $this->guide->id, 1);
        match ($what) {
            'event' => $this->event->update(['status' => 'draft']),
            'ticket' => $this->adult->update(['is_active' => false]),
            'service' => $this->guide->update(['is_active' => false]),
            'last day' => $this->travelTo($this->event->end_date->copy()->addDays(2)),
        };

        $call === 'confirm' ? $page->call('confirm') : $page->set('customer.name', 'Salim');

        $page->assertSee(__('access_point.errors.event_unavailable'));
        $this->assertSame(0, Booking::count());
    }

    public static function goneChoices(): array
    {
        return [['event', 'confirm'], ['ticket', 'confirm'], ['service', 'confirm'], ['last day', 'confirm'], ['ticket', 'typing']];
    }

    public function test_a_failed_send_is_shown_and_can_be_retried(): void
    {
        $page = $this->pageWithTicket()->set('customer.phone', '91234567')->call('confirm')->assertSee(__('access_point.sale.sending', ['to' => '']));
        $booking = Booking::sole();
        $this->assertSame([Booking::SEND_SENDING, null], [$booking->ticket_message_status, $booking->ticket_email_status]);

        $send = fn (MessageResult $result) => (new SendTicketMessage($booking->id))->handle(
            $this->mock(CustomerMessenger::class, fn ($mock) => $mock->shouldReceive('send')->andReturn($result)));

        $send(MessageResult::failed('offline'));
        $page->call('$refresh')->assertSee(__('access_point.sale.send_failed', ['to' => '96891234567']));
        $this->recent()->assertSee(__('access_point.sale.send_failed', ['to' => '96891234567']));

        $page->call('resend', $booking->id, ['message']);
        $this->assertSame(Booking::SEND_SENDING, $booking->fresh()->ticket_message_status);
        $send(new MessageResult(true, MessageResult::SMS));
        $page->call('$refresh')->assertSee(__('access_point.sale.sent', ['to' => '96891234567']));
    }

    public function test_a_failed_email_is_recorded(): void
    {
        BookingSetting::set('ticket_email_enabled', 'true');
        $booking = $this->soldBy($this->ahmed, ['email' => 'salim@example.com']);
        $this->assertSame(Booking::SEND_SENDING, $booking->ticket_email_status);

        (new SendBookingTickets($booking->id))->handle();
        $this->assertSame(Booking::SEND_SENDING, $booking->fresh()->ticket_email_status);
        (new AllTickets($booking))->failed(new RuntimeException('bounced'));
        $this->assertSame(Booking::SEND_FAILED, $booking->fresh()->ticket_email_status);
        (new AllTickets($booking))->send($this->mock(Mailer::class, fn ($mock) => $mock->shouldReceive('send')->once()));
        $this->assertSame(Booking::SEND_SENT, $booking->fresh()->ticket_email_status);

        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));
        (new SendBookingTickets($booking->id))->handle();
        $this->assertSame(Booking::SEND_FAILED, $booking->fresh()->ticket_email_status);
    }

    public function test_checking_in_the_rest_from_recent_sales(): void
    {
        $this->pageWithTicket()->call('changeQuantity', $this->adult->id, 1)->set('checkIn', false)->call('confirm');
        $booking = Booking::sole();
        $stranger = $this->soldBy($this->staff('Sara', 'View:AccessPointSale'));
        $this->actingAs($this->ahmed);

        $page = $this->recent()->call('admit', $booking->id, $booking->attendees[1]->id);
        $page->call('admit', $booking->id, $booking->attendees[1]->id);
        $page->call('admit', $booking->id, $stranger->attendees[0]->id);
        $this->assertSame([$booking->attendees[1]->id], TicketEntry::pluck('booking_attendee_id')->all());

        $page->call('admit', $stranger->id, $stranger->attendees[0]->id)->assertNotFound();
        $this->assertSame(1, TicketEntry::count());
    }

    public function test_the_second_person_to_refund_is_told(): void
    {
        $booking = $this->soldBy($this->ahmed);
        $this->actingAs($this->staff('Boss', 'View:AccessPointSale', 'Refund:Booking'));
        $page = $this->recent()->mountAction('refund', ['booking' => $booking->id]);
        $this->assertTrue($booking->refund());
        $this->assertFalse(Booking::find($booking->id)->refund());

        $page->callMountedAction()->assertNotified(__('access_point.sale.already_refunded'));
    }

    public function test_supervisor_keeps_their_own_sales_after_moving(): void
    {
        $boss = $this->staff('Boss', 'View:AccessPointSale', 'Refund:Booking');
        $booking = $this->soldBy($boss);
        $second = AccessPoint::create(['name' => ['en' => 'Gate 2', 'ar' => 'البوابة 2']]);

        $this->recent()->call('chooseAccessPoint', $second->id)->assertSee($booking->booking_reference);
    }

    private function sharing(): Testable
    {
        return $this->page()->call('openShare');
    }

    private function messengerReturns(MessageResult $result, int $times): void
    {
        $this->mock(CustomerMessenger::class, function ($mock) use ($result, $times) {
            $mock->shouldReceive('canSend')->andReturn(true);
            $mock->shouldReceive('send')->times($times)
                ->withArgs(fn ($to, $text, $type) => $to === '96891234567' && $type === 'booking_link'
                    && str_contains($text, 'Fort Night') && str_contains($text, route('event.booking', $this->event->slug)))
                ->andReturn($result);
        });
    }

    public function test_the_booking_link_is_shared_without_booking_anything(): void
    {
        $this->messengerReturns(new MessageResult(true, MessageResult::WHATSAPP), 1);

        $this->page()->assertSee(__('access_point.sale.share'))->assertDontSee('data-share', false)
            ->set('customer.phone', '9123 4567')
            ->call('openShare')
            ->assertSee('data-share', false)->assertSee('data:image/png;base64', false)
            ->assertSee(route('event.booking', $this->event->slug))
            ->assertSee(__('access_point.sale.share_hint'))
            ->assertSet('sharePhone', '9123 4567')
            ->call('sendLink')
            ->assertHasNoErrors()->assertSee(__('access_point.sale.sent', ['to' => '96891234567']));

        $this->assertSame(0, Booking::count());
    }

    public function test_a_link_that_did_not_go_is_not_called_sent(): void
    {
        $this->messengerReturns(MessageResult::failed('offline'), 1);
        $this->sharing()->set('sharePhone', '91234567')->call('sendLink')
            ->assertSee(__('access_point.sale.link_failed', ['to' => '96891234567']))->assertDontSee(__('access_point.sale.sent', ['to' => '96891234567']));

        $this->messengerReturns(new MessageResult(true, MessageResult::SMS, null, true), 1);
        $this->sharing()->set('sharePhone', '91234567')->call('sendLink')
            ->assertSee(__('access_point.sale.link_demo'))->assertDontSee(__('access_point.sale.sent', ['to' => '96891234567']));
    }

    public function test_a_number_cannot_be_flooded_with_links(): void
    {
        $this->messengerReturns(new MessageResult(true, MessageResult::SMS), 3);
        $page = $this->sharing()->set('sharePhone', '91234567');

        for ($i = 0; $i < 3; $i++) {
            $page->call('sendLink')->assertHasNoErrors();
        }
        // Written another way, it is still the same number.
        $page->set('sharePhone', '+968 9123 4567')->call('sendLink')
            ->assertHasErrors('sharePhone')->assertDontSee(__('access_point.sale.sent', ['to' => '96891234567']));
    }

    public function test_a_wrong_number_is_refused(): void
    {
        $this->messengerReturns(new MessageResult(true, MessageResult::SMS), 0);

        $this->sharing()->set('sharePhone', '12')->call('sendLink')->assertHasErrors('sharePhone');
    }

    public function test_without_messaging_the_qr_code_still_works(): void
    {
        BookingSetting::set('otp_sms_fallback_enabled', '0');
        BookingSetting::set('whatsapp_enabled', '0');

        $this->sharing()->assertSee('data-share', false)->assertDontSee('wire:submit="sendLink"', false);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function notOnSaleOnline(): array
    {
        return [
            'sold only at the gate' => [['booking_channel' => 'kiosk'], []],
            'full' => [['max_attendees' => 0], []],
            'past the online cutoff' => [[], ['booking_cutoff_enabled' => true, 'booking_cutoff_value' => 2, 'booking_cutoff_unit' => 'hours']],
        ];
    }

    #[DataProvider('notOnSaleOnline')]
    public function test_no_link_when_nothing_is_on_sale_online(array $slot, array $event): void
    {
        $this->slot->update($slot);
        $this->event->update($event);
        $this->mock(CustomerMessenger::class, fn ($mock) => $mock->shouldReceive('send')->never());

        $this->sharing()->assertSet('eventId', $this->event->id)
            ->assertDontSee(__('access_point.sale.share'))->assertDontSee('data-share', false)
            ->set('sharePhone', '91234567')->call('sendLink');
    }

    public function test_sharing_is_cleared_for_the_next_customer_and_event(): void
    {
        $other = $this->makeSaleEvent('Winter Fair');
        $this->makeSlot($other);

        $page = $this->page()->call('chooseEvent', $this->event->id)->call('openShare')->set('sharePhone', '91234567');
        $page->call('chooseEvent', $other->id)->assertSet('sharing', false)->assertSet('sharePhone', '');

        $page->call('openShare')->set('sharePhone', '91234567')
            ->call('nextCustomer')->assertSet('sharing', false)->assertSet('sharePhone', '');
    }
}
