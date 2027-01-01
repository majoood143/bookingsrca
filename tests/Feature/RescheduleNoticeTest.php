<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\BookingResource\Pages\ViewBooking;
use App\Jobs\SendBookingTickets;
use App\Jobs\SendTicketMessage;
use App\Mail\AllTickets;
use App\Mail\BookingConfirmation;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\MessageLog;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use App\Policies\BookingPolicy;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// Moving one or many bookings, and telling the customers in staff's own words.
class RescheduleNoticeTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private TicketType $adult;

    private TimeSlot $old;

    private TimeSlot $new;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        app()->setLocale('en');
        BookingSetting::clearCache();
        BookingSetting::set('ticket_message_enabled', 'true');
        BookingSetting::set('otp_sms_fallback_enabled', 'true');
        BookingSetting::set('sms_driver', 'log');

        $this->event = $this->makeEvent('boat-trip');
        $this->adult = TicketType::create(['event_id' => $this->event->id, 'name' => ['en' => 'Adult', 'ar' => 'بالغ'], 'description' => ['en' => '', 'ar' => ''], 'price' => 5, 'quantity_available' => 100, 'is_active' => true]);
        $this->old = $this->slot($this->event, 2, 50);
        $this->new = $this->slot($this->event, 3, 3);

        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
    }

    private function makeEvent(string $slug): Event
    {
        return Event::create([
            'title' => ['en' => 'Boat trip', 'ar' => 'رحلة بحرية'], 'description' => ['en' => 'd', 'ar' => 'و'], 'slug' => $slug,
            'location' => ['en' => 'Khasab', 'ar' => 'خصب'], 'organizer' => 'Org', 'status' => 'published', 'max_attendees' => 100,
            'start_date' => now()->addDay()->format('Y-m-d'), 'end_date' => now()->addMonth()->format('Y-m-d'),
        ]);
    }

    private function slot(Event $event, int $daysAhead, int $max): TimeSlot
    {
        return TimeSlot::create(['event_id' => $event->id, 'date' => now()->addDays($daysAhead)->format('Y-m-d'), 'start_time' => '10:00', 'end_time' => '11:00', 'max_attendees' => $max, 'is_active' => true]);
    }

    private function booking(array $extra = [], array $contact = []): Booking
    {
        $booking = Booking::create([
            'event_id' => $this->event->id, 'time_slot_id' => $this->old->id, 'ticket_type_id' => $this->adult->id, 'event_date' => $this->old->date,
            'quantity' => 1, 'ticket_price' => 5, 'services_price' => 0, 'total_price' => 5,
            'status' => Booking::STATUS_CONFIRMED, 'source' => 'online', 'locale' => 'en', ...$extra,
        ]);
        $booking->attendees()->create(['ticket_type_id' => $this->adult->id, 'first_name' => 'Sara', 'last_name' => 'Ali', 'email' => 'sara@example.com', 'phone' => '91234567', ...$contact]);

        return $booking->fresh();
    }

    private function form(array $extra = []): array
    {
        return ['event_date' => $this->new->date->format('Y-m-d'), 'time_slot_id' => $this->new->id, ...$extra];
    }

    private function bulk(string $name = 'reschedule'): TestAction
    {
        return TestAction::make($name)->table()->bulk();
    }

    public function test_one_customer_is_told_the_old_and_the_new_time_in_the_text_staff_wrote(): void
    {
        $booking = $this->booking();

        Livewire::test(ListBookings::class)
            ->callTableAction('reschedule', $booking, $this->form(['channels' => ['message', 'email'], 'notice_en' => "Bad weather. Was :old_date :old_time, now :date :time\n:link"]))
            ->assertHasNoTableActionErrors();

        $booking->refresh();
        $this->assertSame($this->new->id, $booking->time_slot_id);
        $this->assertSame('Bad weather. Was '.$this->old->date->format('d/m/Y').' '.$this->old->getTimeRange().', now '.$this->new->date->format('d/m/Y').' '.$this->new->getTimeRange()
            ."\n".route('booking.success', $booking->booking_reference), $booking->reschedule_notice);
        $this->assertSame(Booking::SEND_SENDING, $booking->rescheduleNoticeStatus());
        Mail::assertNotQueued(BookingConfirmation::class);

        app()->call([new SendTicketMessage($booking->id), 'handle']);
        $log = MessageLog::sole();
        $this->assertSame(['reschedule', $booking->reschedule_notice], [$log->type, $log->message]);
        $this->assertSame(Booking::SEND_SENT, $booking->fresh()->rescheduleNoticeStatus());

        (new SendBookingTickets($booking->id))->handle();
        Mail::assertQueued(AllTickets::class, 1);
    }

    public function test_the_email_says_it_moved_and_escapes_the_text(): void
    {
        $booking = $this->booking();
        $booking->forceFill(['reschedule_notice' => "<b>Moved</b>\nSee you"])->save();

        $mail = new AllTickets($booking);
        $mail->assertHasSubject(__('event_booking.email.rescheduled_subject', ['reference' => $booking->booking_reference]));
        $mail->assertSeeInHtml("&lt;b&gt;Moved&lt;/b&gt;<br />\nSee you", false);
        $mail->assertDontSeeInHtml('Thank you for your booking!');
    }

    public function test_a_bulk_move_takes_who_fits_and_tells_each_in_their_language(): void
    {
        $first = $this->booking(['quantity' => 2]);
        $tooMany = $this->booking(['quantity' => 2]);
        $arabic = $this->booking(['locale' => 'ar']);
        $cancelled = $this->booking(['status' => Booking::STATUS_CANCELLED]);

        Livewire::test(ListBookings::class)
            ->selectTableRecords([$first->id, $tooMany->id, $arabic->id, $cancelled->id])
            ->callAction($this->bulk(), $this->form(['channels' => ['email'], 'notice_en' => 'Moved to :date', 'notice_ar' => 'نُقل إلى :date']))
            ->assertHasNoFormErrors()
            ->assertNotified(__('booking.reschedule.bulk_done', ['moved' => 2, 'failed' => 2]));

        $date = $this->new->date->format('d/m/Y');
        $this->assertSame("Moved to {$date}", $first->fresh()->reschedule_notice);
        $this->assertSame("نُقل إلى {$date}", $arabic->fresh()->reschedule_notice);
        foreach ([$tooMany, $cancelled] as $booking) {
            $this->assertSame([$this->old->id, null], [$booking->fresh()->time_slot_id, $booking->fresh()->reschedule_notice]);
        }
    }

    public function test_bookings_waiting_for_payment_move_without_a_message(): void
    {
        $pending = $this->booking(['status' => Booking::STATUS_PENDING]);

        Livewire::test(ListBookings::class)->selectTableRecords([$pending->id])->callAction($this->bulk(), $this->form())->assertHasNoFormErrors();

        $this->assertSame([$this->new->id, null], [$pending->fresh()->time_slot_id, $pending->fresh()->reschedule_notice]);
    }

    public function test_bookings_of_two_events_cannot_be_moved_together(): void
    {
        $here = $this->booking();
        $other = $this->makeEvent('other');
        $there = $this->booking(['event_id' => $other->id, 'time_slot_id' => $this->slot($other, 2, 50)->id]);

        Livewire::test(ListBookings::class)
            ->selectTableRecords([$here->id, $there->id])
            ->callAction($this->bulk(), $this->form(['channels' => []]))
            ->assertHasFormErrors(['time_slot_id']);

        $this->assertSame($this->old->id, $here->fresh()->time_slot_id);
    }

    public function test_the_preview_fills_in_the_text_and_counts_sms_parts(): void
    {
        $booking = $this->booking();

        Livewire::test(ListBookings::class)
            ->mountTableAction('reschedule', $booking)
            ->assertMountedActionModalSee(__('booking.reschedule.preview_wait'))
            ->setTableActionData($this->form())
            ->setTableActionData(['notice_en' => 'New day <i>:date</i> :link'])
            ->assertMountedActionModalSee('New day <i>'.$this->new->date->format('d/m/Y').'</i>')
            ->assertMountedActionModalSee('SMS parts each: 1')
            ->assertMountedActionModalDontSee(__('booking.reschedule.notice_ar'));
    }

    public function test_a_phone_message_needs_the_link_but_an_email_does_not(): void
    {
        $booking = $this->booking();

        Livewire::test(ListBookings::class)
            ->callTableAction('reschedule', $booking, $this->form(['channels' => ['message'], 'notice_en' => 'Moved']))
            ->assertHasTableActionErrors(['notice_en']);
        $this->assertSame($this->old->id, $booking->fresh()->time_slot_id);

        Livewire::test(ListBookings::class)
            ->callTableAction('reschedule', $booking, $this->form(['channels' => ['email'], 'notice_en' => 'Moved']))
            ->assertHasNoTableActionErrors();
        $this->assertSame($this->new->id, $booking->fresh()->time_slot_id);
    }

    public function test_customers_not_reached_are_listed_and_sent_the_same_text_again(): void
    {
        $state = fn (?string $message, ?string $email) => tap($this->booking(), fn (Booking $b) => $b->forceFill(['reschedule_notice' => 'Moved', 'ticket_message_status' => $message, 'ticket_email_status' => $email])->save());
        $failed = $state(Booking::SEND_FAILED, null);
        $alsoFailed = $state(Booking::SEND_FAILED, Booking::SEND_FAILED);
        $reached = $state(Booking::SEND_FAILED, Booking::SEND_SENT);
        $waiting = $state(Booking::SEND_SENDING, null);
        $neverMoved = $this->booking();

        $page = Livewire::test(ListBookings::class)
            ->assertTableActionVisible('resend_reschedule_notice', $failed)
            ->assertTableActionHidden('resend_reschedule_notice', $reached)
            ->assertTableActionHidden('resend_reschedule_notice', $neverMoved)
            ->filterTable('reschedule_notice_failed')
            ->assertCanSeeTableRecords([$failed, $alsoFailed])
            ->assertCanNotSeeTableRecords([$reached, $waiting, $neverMoved]);
        Livewire::test(ViewBooking::class, ['record' => $failed->getRouteKey()])->assertActionVisible('resend_reschedule_notice');

        $page->callTableAction('resend_reschedule_notice', $failed, ['channels' => ['email']])->assertHasNoTableActionErrors();
        $this->assertSame(['Moved', Booking::SEND_SENDING], [$failed->fresh()->reschedule_notice, $failed->fresh()->rescheduleNoticeStatus()]);

        Livewire::test(ListBookings::class)
            ->selectTableRecords([$failed->id, $alsoFailed->id, $reached->id])
            ->callAction($this->bulk('resend_reschedule_notice'), ['channels' => ['message']])
            ->assertNotified(__('booking.reschedule.resent', ['count' => 1]));
        $this->assertSame(Booking::SEND_SENDING, $alsoFailed->fresh()->ticket_message_status);
        $this->assertSame(Booking::SEND_FAILED, $reached->fresh()->ticket_message_status);
    }

    public function test_bulk_resend_says_whom_it_skipped_and_reaches_sent_ones_only_when_asked(): void
    {
        $state = fn (?string $notice, ?string $email) => tap($this->booking(), fn (Booking $b) => $b->forceFill(['reschedule_notice' => $notice, 'ticket_email_status' => $email])->save());
        $sent = $state('Moved', Booking::SEND_SENT);
        $sending = $state('Moved', Booking::SEND_SENDING);
        $never = $state(null, null);
        $resend = fn (array $data) => Livewire::test(ListBookings::class)
            ->selectTableRecords([$sent->id, $sending->id, $never->id])
            ->callAction($this->bulk('resend_reschedule_notice'), ['channels' => ['email'], ...$data]);
        $skipped = fn (string ...$why) => implode('<br>', array_map(fn ($key) => __("booking.reschedule.skipped.{$key}", ['count' => 1]), $why));

        $resend([])->assertNotified(Notification::make()->warning()->persistent()
            ->title(__('booking.reschedule.resent', ['count' => 0]))->body($skipped('sent', 'sending', 'none')));
        $this->assertSame(Booking::SEND_SENT, $sent->fresh()->ticket_email_status);

        $resend(['include_sent' => true])->assertNotified(Notification::make()->success()->persistent()
            ->title(__('booking.reschedule.resent', ['count' => 1]))->body($skipped('sending', 'none')));
        $this->assertSame(['Moved', Booking::SEND_SENDING], [$sent->fresh()->reschedule_notice, $sent->fresh()->ticket_email_status]);
        $this->assertNull($never->fresh()->ticket_email_status);
    }

    public function test_a_second_move_or_a_plain_ticket_send_drops_the_old_text(): void
    {
        $booking = $this->booking();
        $booking->forceFill(['reschedule_notice' => 'Moved', 'ticket_email_status' => Booking::SEND_FAILED])->save();
        $booking->reschedule($this->new->id);
        $this->assertSame([null, null], [$booking->fresh()->reschedule_notice, $booking->fresh()->ticket_email_status]);

        $booking->sendConfirmationNotifications(['email'], 'Moved');
        $booking->sendConfirmationNotifications(['email']);
        $this->assertNull($booking->fresh()->reschedule_notice);
    }

    public function test_staff_who_cannot_edit_bookings_cannot_move_many(): void
    {
        $this->booking();
        $this->app->forgetInstance(\Illuminate\Contracts\Auth\Access\Gate::class);
        Gate::clearResolvedInstances();
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->givePermissionTo(Permission::findOrCreate('ViewAny:Booking', 'web'));
        Permission::findOrCreate('Update:Booking', 'web');
        Gate::define('ViewAny:Booking', fn () => true);
        Gate::policy(Booking::class, BookingPolicy::class);

        Livewire::actingAs($viewer)->test(ListBookings::class)
            ->assertActionHidden($this->bulk())
            ->assertActionHidden($this->bulk('resend_reschedule_notice'));
    }
}
