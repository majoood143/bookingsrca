<?php

namespace Tests\Feature;

use App\Exceptions\SaleException;
use App\Filament\Pages\AccessPointSale;
use App\Filament\Pages\ServiceCheckIn;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\BookingResource\Pages\ViewBooking;
use App\Jobs\SendTicketMessage;
use App\Mail\AllTickets;
use App\Mail\BookingConfirmation;
use App\Mail\IndividualTicket;
use App\Models\AccessPoint;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\ServiceEntry;
use App\Models\User;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Messaging\MessageResult;
use App\Services\StaffBookingService;
use App\Services\StaffCollections;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Concerns\MakesAccessPointSales;
use Tests\TestCase;

// A service sold to someone who already has an entry ticket: "Already has a ticket" at the access point.
class LaterServiceSaleTest extends TestCase
{
    use MakesAccessPointSales, RefreshDatabase;

    private AccessPoint $counter;

    private User $sara;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSale();
        BookingSetting::clearCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->guide->update(['requires_checkin' => true]);
        $this->counter = AccessPoint::create(['name' => ['en' => 'Circus counter', 'ar' => 'السيرك']]);
        $this->sara = $this->staff('Sara', 'View:AccessPointSale');
        $this->actingAs($this->sara);
        session(['access_point_id' => $this->counter->id]);
    }

    // Bought online by default; Ahmed at Gate 1 sold it when $guides is given.
    private function entry(int $tickets = 2, int $guides = 0): Booking
    {
        $attendees = array_fill(0, $tickets, ['ticket_type_id' => $this->adult->id, 'first_name' => 'Maryam', 'last_name' => '']);
        $attendees[0]['extra_service_ids'] = array_fill(0, $guides, $this->guide->id);

        return app(StaffBookingService::class)->create(
            ['event_id' => $this->event->id, 'time_slot_id' => $this->slot->id, 'event_date' => today()->format('Y-m-d')], $attendees,
        );
    }

    private function add(Booking $entry, int $count = 1, float $expected = 4, array $payment = ['method' => 'cash'], ?string $token = null, ?AccessPoint $point = null): Booking
    {
        return app(StaffBookingService::class)->addServices(
            $point ?? $this->counter, $entry, [$this->guide->id => $count], $payment, $expected, $token ?? (string) Str::uuid(),
        );
    }

    public function test_a_service_not_sold_on_the_tickets_day_cannot_be_added(): void
    {
        $entry = $this->entry();
        $this->guide->update(['day_types' => ['females']]);

        try {
            $this->add($entry);
            $this->fail('Sold a service on a day it is not for.');
        } catch (SaleException) {
            $this->assertSame(1, Booking::count());
        }

        $this->event->update(['special_days' => [['type' => 'females', 'dates' => [today()->format('Y-m-d')]]]]);
        $this->assertEquals(4, $this->add($entry)->total_price);
    }

    public function test_every_confirmation_lists_the_services_and_how_many(): void
    {
        BookingSetting::set('ticket_message_enabled', 'true');
        $this->guide->update(['name' => ['en' => 'Guide', 'ar' => 'مرشد']]);

        foreach (['en' => 'Guide × 2', 'ar' => 'مرشد × 2'] as $locale => $label) {
            $entry = $this->entry(tickets: 2, guides: 1);
            $entry->attendees->each->update(['phone' => '96891234567']);
            $entry->update(['locale' => $locale]);
            $plain = $this->entry(tickets: 1);
            $plain->attendees->each->update(['phone' => '96891234567']);
            $plain->update(['locale' => $locale]);
            $this->add($entry);

            app()->setLocale($locale);
            $entry = $entry->fresh();
            $shared = __('event_booking.success.services_shared');
            foreach ([new AllTickets($entry), new BookingConfirmation($entry), new IndividualTicket($entry->attendees->first())] as $mail) {
                $mail->assertSeeInHtml($label);
                $mail->assertSeeInHtml($shared);
            }
            $pdf = fn (Booking $booking) => view('tickets.individual', ['attendee' => $booking->attendees->first(), 'booking' => $booking, 'qrCode' => null, 'headerBg' => null, 'locale' => $locale])->render();
            $this->assertStringContainsString($label, $pdf($entry));
            $this->assertStringContainsString($shared, $pdf($entry));
            $this->assertStringNotContainsString($shared, $pdf($plain->fresh()));
            app()->setLocale('en');

            $texts = collect();
            $messenger = $this->mock(CustomerMessenger::class, fn ($mock) => $mock->shouldReceive('send')->twice()
                ->andReturnUsing(function ($to, $text) use ($texts) {
                    $texts->push($text);

                    return new MessageResult(true, MessageResult::SMS);
                }));
            (new SendTicketMessage($entry->id))->handle($messenger);
            (new SendTicketMessage($plain->id))->handle($messenger);
            $this->assertStringContainsString("\n".__('booking.ticket_message_services', ['services' => $label], $locale)."\n", $texts[0]);
            $this->assertStringNotContainsString(__('booking.ticket_message_services', ['services' => ''], $locale), $texts[1]);
            $this->assertStringNotContainsString(':services', $texts[1]);
        }
    }

    public function test_the_whatsapp_chat_opens_with_the_ticket_message(): void
    {
        $entry = $this->entry(tickets: 1, guides: 1);
        $this->assertNull($entry->fresh()->whatsappUrl());

        $entry->attendees->first()->update(['phone' => '050 123 4567']);
        $this->assertSame('971501234567', $entry->attendees()->first()->phone);

        $url = $entry->fresh()->whatsappUrl();
        $this->assertStringStartsWith('https://wa.me/971501234567?text=', $url);
        $text = rawurldecode(explode('text=', $url)[1]);
        foreach ([$entry->booking_reference, 'Fort Night', 'Guide × 1', route('booking.success', $entry->booking_reference)] as $detail) {
            $this->assertStringContainsString($detail, $text);
        }
        $this->assertStringContainsString($entry->booking_reference, $text);

        $viewer = $this->staff('Viewer', 'ViewAny:Booking', 'View:Booking');
        $this->actingAs($viewer);
        Livewire::test(ViewBooking::class, ['record' => $entry->id])->assertActionVisible('whatsapp_chat')->assertActionHasUrl('whatsapp_chat', $url);
        Livewire::test(ListBookings::class)->assertTableActionHasUrl('whatsapp_chat', $url, $entry);

        $entry->fresh()->cancel();
        $this->assertNull($entry->fresh()->whatsappUrl());
    }

    private function assertRefused(string $reason, callable $sale): void
    {
        $before = Booking::count();
        try {
            $sale();
        } catch (SaleException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('access_point.', $e->getMessage());
            $this->assertSame($before, Booking::count());

            return;
        }
        $this->fail("Expected the sale to be refused: {$reason}");
    }

    private function scan(string $code): Testable
    {
        return Livewire::test(AccessPointSale::class)->set('hasTicket', true)->set('data.code', $code)->call('search');
    }

    public function test_it_is_a_sale_of_its_own_that_takes_no_place(): void
    {
        $entry = $this->entry();
        $sale = $this->add($entry, 2, 8, ['method' => 'split', 'cash_part' => 3, 'reference' => '4829']);

        $this->assertSame([$entry->id, 0, '8.000', 'confirmed', 'paid', $this->counter->id, $this->sara->id], [
            $sale->parent_booking_id, $sale->quantity, $sale->fresh()->total_price, $sale->status, $sale->fresh()->payment_status, $sale->access_point_id, $sale->created_by,
        ]);
        $this->assertSame(0, $sale->attendees()->count());
        $this->assertSame('30.000', $entry->fresh()->total_price);
        $this->assertSame(8, $this->slot->fresh()->getRemainingCapacity());
        $this->assertSame(98, $this->adult->fresh()->getRemainingQuantity());
        $this->assertSame(2, (int) $this->adult->fresh()->quantity_sold);
        $this->assertSame(48, $this->guide->fresh()->getRemainingQuantity());

        $row = app(StaffCollections::class)->perAccessPoint(today(), today()->endOfDay())[$this->counter->id];
        $this->assertSame([1, 3.0, 5.0], [$row['sales'], $row['cash_to_hand_over'], $row['visa_net']]);
    }

    public function test_the_same_ticket_gets_in_to_the_service(): void
    {
        $entry = $this->entry(1);
        $ticket = $entry->attendees[0];
        $this->assertSame('not_bought', $this->guide->admit($ticket));

        $sale = $this->add($entry);
        $this->assertInstanceOf(ServiceEntry::class, $this->guide->admit($ticket));
        $this->assertSame('all_used', $this->guide->admit($ticket));

        $sale->refund();
        ServiceEntry::query()->delete();
        $this->assertSame('not_bought', $this->guide->admit($ticket));
    }

    public function test_the_sales_own_reference_works_at_the_service_too(): void
    {
        $sale = $this->add($this->entry(1));
        Gate::before(fn () => true);

        Livewire::test(ServiceCheckIn::class)->set('serviceId', $this->guide->id)
            ->set('data.code', $sale->booking_reference)->call('search')->assertSet('scanResult.status', 'success');
    }

    public function test_one_per_ticket_counting_what_they_have(): void
    {
        $entry = $this->entry(tickets: 3, guides: 1);
        $first = $this->add($entry);
        $this->assertRefused('service_limit', fn () => $this->add($entry, 2, 8));
        $this->add($entry);
        $this->assertRefused('service_limit', fn () => $this->add($entry));

        // A refunded one can be bought again.
        $first->refund();
        $this->add($entry);
        $this->assertRefused('nothing_chosen', fn () => $this->add($entry, 0, 0));
    }

    public function test_the_stock_limit_holds(): void
    {
        $entry = $this->entry();
        $this->guide->update(['quantity_available' => 1]);
        $this->assertRefused('sold_out', fn () => $this->add($entry, 2, 8));
        $this->add($entry);
        $this->assertRefused('sold_out', fn () => $this->add($entry));
    }

    public function test_repeats_price_changes_and_missing_reference(): void
    {
        $entry = $this->entry();
        $token = (string) Str::uuid();
        $this->assertTrue($this->add($entry, token: $token)->is($this->add($entry, token: $token)));
        $this->assertRefused('price_changed', fn () => $this->add($entry, expected: 3));
        $this->assertRefused('reference_required', fn () => $this->add($entry, payment: ['method' => 'visa']));
    }

    public function test_tickets_that_cannot_be_added_to(): void
    {
        $entry = $this->entry();
        $other = $this->makeSaleEvent('Other');
        $this->assertRefused('ticket_other_event', fn () => $this->add($entry, point: AccessPoint::create(['name' => ['en' => 'X', 'ar' => 'X'], 'event_id' => $other->id])));
        $this->assertRefused('inactive_point', fn () => $this->add($entry, point: AccessPoint::create(['name' => ['en' => 'Y', 'ar' => 'Y'], 'is_active' => false])));
        $this->assertRefused('event_unavailable', fn () => app(StaffBookingService::class)->addServices(
            $this->counter, $entry, [$this->makeService($other, 1)->id => 1], ['method' => 'cash'], 1, (string) Str::uuid(),
        ));

        foreach (['pending', 'cancelled', 'refunded'] as $status) {
            $entry->update(['status' => $status]);
            $this->assertRefused('ticket_not_confirmed', fn () => $this->add($entry));
        }
        $entry->update(['status' => 'checked_in']);
        $this->add($entry);

        $this->travel(1)->days();
        $this->assertRefused('ticket_wrong_date', fn () => $this->add($entry));
    }

    public function test_the_event_has_started_and_sells_nothing_else(): void
    {
        $entry = $this->entry();
        $this->travelTo(today()->setTime(10, 30));

        $this->scan($entry->attendees[0]->ticket_number)->assertSet('ownerId', $entry->id)
            ->call('changeService', $this->guide->id, 1)->call('confirm')->assertSet('problem', null);
        $this->assertSame(1, $entry->laterSales()->count());
    }

    public function test_later_sales_are_refunded_before_the_entry(): void
    {
        $entry = $this->entry();
        $sale = $this->add($entry);

        foreach (['refund', 'cancel'] as $undo) {
            try {
                $entry->fresh()->{$undo}();
                $this->fail("{$undo} went through");
            } catch (SaleException $e) {
                $this->assertStringContainsString($sale->booking_reference, $e->getMessage());
            }
            $this->assertSame('confirmed', $entry->fresh()->status);
        }

        $sale->refund();
        $this->assertSame([2, 0, 2], [(int) $this->slot->fresh()->current_bookings, (int) $this->guide->fresh()->quantity_used, (int) $this->adult->fresh()->quantity_sold]);
        $this->assertTrue($entry->fresh()->refund());
    }

    public function test_admin_is_told_why_a_refund_or_cancel_does_not_go_through(): void
    {
        Gate::before(fn () => true);
        $entry = $this->entry();
        $sale = $this->add($entry);

        foreach (['refund', 'cancel'] as $action) {
            Livewire::test(ViewBooking::class, ['record' => $entry->id])->callAction($action)
                ->assertNotified(__('access_point.errors.later_sales', ['references' => $sale->booking_reference]));
        }
        $this->assertSame('confirmed', $entry->fresh()->status);
    }

    public function test_moving_the_entry_moves_the_later_sale(): void
    {
        $entry = $this->entry();
        $sale = $this->add($entry);
        $tomorrow = $this->makeSlot($this->event, ['date' => today()->addDay()->format('Y-m-d')]);

        $entry->fresh()->reschedule($tomorrow->id);
        $this->assertSame([$tomorrow->id, $tomorrow->date->format('Y-m-d')], [$sale->fresh()->time_slot_id, $sale->fresh()->event_date->format('Y-m-d')]);

        $this->expectExceptionMessage(__('booking.reschedule.later_sale'));
        $sale->fresh()->reschedule($this->slot->id);
    }

    // ── The screen ──────────────────────────────────────────────────────────

    public function test_selling_from_the_screen(): void
    {
        $entry = $this->entry(tickets: 2, guides: 1);
        $page = $this->scan(' '.strtolower($entry->attendees[1]->ticket_number).' ')
            ->assertSet('ownerId', $entry->id)->assertSee('Maryam')->assertSee($entry->booking_reference);
        $this->assertSame('service', $page->instance()->missing());

        // One of two tickets has a guide already, so one more is the most.
        $page->call('changeService', $this->guide->id, 1)->call('changeService', $this->guide->id, 1)
            ->assertSet("services.{$this->guide->id}", 1)->call('confirm');

        $sale = $entry->laterSales()->sole();
        $page->assertSet('bookingId', $sale->id)->assertSee(__('access_point.sale.same_qr'))->assertDontSee('class="qr"', false)
            ->call('runAfterSale')->assertSet('problem', null);

        // Ready for the next person in the circus queue.
        $page->call('nextCustomer')->assertSet('hasTicket', true)->assertSet('ownerId', null)->assertSet('services', []);

        Livewire::test(AccessPointSale::class)->set('recent', true)
            ->assertSee($sale->booking_reference)->assertSee('1 × Guide')->assertSee('Maryam')
            ->call('updateCustomer', $sale->id, ['name' => 'X'])->assertNotFound();
    }

    public function test_a_ticket_that_cannot_be_used_says_why(): void
    {
        $this->scan('TKT-NOPE')->assertSet('ownerId', null)->assertSee(__('access_point.errors.ticket_not_found'));

        $entry = $this->entry();
        $entry->update(['status' => 'cancelled']);
        $this->scan($entry->booking_reference)->assertSet('ownerId', null)->assertSee(__('access_point.errors.ticket_not_confirmed'));
    }

    public function test_switching_between_the_two_ways_starts_clean(): void
    {
        $entry = $this->entry();
        $this->scan($entry->attendees[0]->ticket_number)->call('changeService', $this->guide->id, 1)
            ->set('hasTicket', false)->assertSet('ownerId', null)->assertSet('services', [])
            ->call('changeQuantity', $this->adult->id, 1)
            ->set('hasTicket', true)->assertSet('quantities', []);
    }

    public function test_a_supervisor_is_told_to_refund_the_later_sale_first(): void
    {
        $entry = $this->entry();
        $entry->update(['source' => 'access_point', 'access_point_id' => $this->counter->id]);
        $sale = $this->add($entry);
        $this->actingAs($this->staff('Boss', 'View:AccessPointSale', 'Refund:Booking'));

        $page = Livewire::test(AccessPointSale::class)->set('recent', true);
        $page->callAction('refund', [], ['booking' => $entry->id])->assertNotified(__('access_point.errors.later_sales', ['references' => $sale->booking_reference]));
        $this->assertSame('confirmed', $entry->fresh()->status);

        $page->callAction('refund', [], ['booking' => $sale->id]);
        $page->callAction('refund', [], ['booking' => $entry->id]);
        $this->assertSame(['refunded', 'refunded'], [$sale->fresh()->status, $entry->fresh()->status]);
    }

    public function test_the_admin_page_shows_the_link_both_ways(): void
    {
        Gate::before(fn () => true);
        $entry = $this->entry();
        $sale = $this->add($entry);

        Livewire::test(ViewBooking::class, ['record' => $sale->id])->assertOk()
            ->assertSchemaStateSet(['added_to' => $entry->booking_reference])->assertActionHidden('reschedule');
        Livewire::test(ViewBooking::class, ['record' => $entry->id])
            ->assertSchemaStateSet(['later_sales' => "{$sale->booking_reference} (Confirmed)"]);
    }

    public function test_the_admin_api_refuses_too(): void
    {
        Gate::before(fn () => true);
        $entry = $this->entry();
        $this->add($entry);

        $this->actingAs($this->sara, 'sanctum')->putJson("/api/admin/bookings/{$entry->id}", ['status' => 'refunded'])->assertUnprocessable();
        $this->assertSame('confirmed', $entry->fresh()->status);
    }

    // ── The admin "Check in" button ─────────────────────────────────────────

    public function test_a_checked_in_booking_still_counts_as_sold(): void
    {
        Gate::before(fn () => true);
        $entry = $this->entry(tickets: 2, guides: 1);
        $left = fn () => [$this->slot->fresh()->getRemainingCapacity(), $this->adult->fresh()->getRemainingQuantity(), $this->guide->fresh()->getRemainingQuantity()];
        $this->assertSame([8, 98, 49], $left());

        Livewire::test(ViewBooking::class, ['record' => $entry->id])->callAction('check_in');
        $this->assertSame('checked_in', $entry->fresh()->status);
        $this->assertSame([8, 98, 49], $left());

        $this->slot->update(['max_attendees' => 2]);
        $this->assertContains(today()->format('Y-m-d'), collect($this->event->fresh()->getSoldOutDates())->all());
    }
}
