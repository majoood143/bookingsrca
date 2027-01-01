<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings\GeneralSettings;
use App\Jobs\SendBookingAlert;
use App\Mail\AllTickets;
use App\Mail\BookingConfirmation;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\MessageLog;
use App\Models\User;
use App\Support\MessagingSettings;
use App\Support\SmsText;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;
use WallaceMartinss\FilamentEvolution\Models\WhatsappInstance;

// General Settings → Messaging: admin alerts and customer tickets for confirmed bookings.
class BookingAlertsTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        app()->setLocale('en');
        BookingSetting::clearCache();
        BookingSetting::set('otp_sms_fallback_enabled', 'true');
        BookingSetting::set('sms_driver', 'log');
    }

    private function enableAlerts(array $sources = MessagingSettings::ALERT_SOURCES): void
    {
        BookingSetting::set('booking_alerts_enabled', 'true');
        BookingSetting::set('booking_alert_sources', json_encode($sources));
        BookingSetting::set('booking_alert_whatsapp', json_encode(['96891111111']));
        BookingSetting::set('booking_alert_sms', json_encode(['96892222222']));
        BookingSetting::set('booking_alert_email', json_encode(['boss@example.com']));
    }

    private function pendingBooking(string $source = 'online'): Booking
    {
        $event = $this->makeRentalEvent();
        $booking = $this->rentalBooking($event, [$this->rentalSlot($event, today()->addDay()->format('Y-m-d'), '18:00')], ['source' => $source, 'locale' => 'en']);
        $booking->attendees()->create(['ticket_type_id' => $event->rentalTicketType()->id, 'first_name' => 'Sara', 'last_name' => 'Ali', 'email' => 'sara@example.com', 'phone' => '91234567']);

        return $booking->fresh();
    }

    private function connectWhatsApp(): void
    {
        config(['filament-evolution.api.base_url' => 'https://evolution.test', 'filament-evolution.api.api_key' => 'key']);
        BookingSetting::set('whatsapp_enabled', 'true');
        WhatsappInstance::create(['name' => 'main', 'number' => '96890000000', 'status' => 'open']);
        Http::fake(['evolution.test/*' => Http::response(['key' => ['id' => 'MSG1', 'remoteJid' => 'x']])]);
    }

    public function test_every_recipient_gets_the_details_when_a_booking_is_confirmed(): void
    {
        $this->enableAlerts();
        $booking = $this->pendingBooking();
        $this->assertSame(0, MessageLog::count());

        $booking->confirm();

        $logs = MessageLog::where('type', 'booking_alert')->get()->keyBy('recipient');
        $this->assertEqualsCanonicalizing(['96891111111', '96892222222'], $logs->keys()->all());
        foreach ([$booking->booking_reference, 'Padel Court 1', 'Sara Ali', '91234567', '15.000'] as $detail) {
            $this->assertStringContainsString($detail, $logs['96892222222']->message);
        }
        $this->assertStringContainsString('/admin/bookings/'.$booking->id, $logs['96891111111']->message);
        $this->assertStringNotContainsString('/admin/', $logs['96892222222']->message);

        $emails = collect(app('mailer')->getSymfonyTransport()->messages())->map->getOriginalMessage()
            ->filter(fn ($mail) => $mail->getTo()[0]->getAddress() === 'boss@example.com');
        $this->assertCount(1, $emails);
        $this->assertStringContainsString($booking->booking_reference, $emails->first()->getTextBody());
    }

    public function test_no_alert_when_off_silent_or_from_an_unchosen_source(): void
    {
        Queue::fake([SendBookingAlert::class]);

        $this->pendingBooking()->confirm();

        $this->enableAlerts(['online']);
        $this->pendingBooking('kiosk')->confirm();
        $this->pendingBooking()->confirm(notify: false);

        Queue::assertNothingPushed();
    }

    public function test_moving_a_booking_does_not_alert_again(): void
    {
        $this->enableAlerts();
        $booking = $this->pendingBooking();
        $booking->confirm();
        $before = MessageLog::where('type', 'booking_alert')->count();

        $booking->sendConfirmationNotifications();

        $this->assertSame($before, MessageLog::where('type', 'booking_alert')->count());
    }

    public function test_customer_gets_the_ticket_link_by_sms_only_when_switched_on(): void
    {
        $this->pendingBooking('kiosk')->confirm();
        $this->assertSame(0, MessageLog::where('type', 'tickets')->count());

        BookingSetting::set('ticket_message_enabled', 'true');
        $booking = $this->pendingBooking('kiosk');
        $booking->confirm();

        $log = MessageLog::where('type', 'tickets')->sole();
        $this->assertSame(['sms', '96891234567'], [$log->channel, $log->recipient]);
        $this->assertStringContainsString(route('booking.success', $booking->booking_reference), $log->message);
    }

    public function test_a_ticket_text_waiting_for_the_laptop_is_not_called_sent_until_it_is(): void
    {
        BookingSetting::set('ticket_message_enabled', 'true');
        BookingSetting::set('sms_driver', 'phone_agent');
        BookingSetting::set('sms_phone_url', 'http://192.168.1.50:8080');
        $booking = $this->pendingBooking();
        $booking->confirm();
        MessageLog::query()->delete();

        $booking->sendConfirmationNotifications(['message']);
        $this->assertSame(Booking::SEND_SENDING, $booking->fresh()->ticket_message_status);

        MessageLog::where('type', 'tickets')->sole()->settle(MessageLog::STATUS_SENT);
        $this->assertSame(Booking::SEND_SENT, $booking->fresh()->ticket_message_status);

        $booking->sendConfirmationNotifications(['message']);
        $this->travel(25)->hours();
        MessageLog::settleStale();
        $this->assertSame(Booking::SEND_FAILED, $booking->fresh()->ticket_message_status);
    }

    public function test_the_ticket_sms_is_the_short_text_and_can_be_changed_per_language(): void
    {
        BookingSetting::set('ticket_message_enabled', 'true');
        BookingSetting::set('ticket_sms_text_ar', 'تذاكر :reference :link');

        $english = $this->pendingBooking('kiosk');
        $english->confirm();
        $link = route('booking.success', $english->booking_reference);
        $sent = MessageLog::where('type', 'tickets')->sole()->message;
        $this->assertStringStartsWith("Booking confirmed: {$english->event->title}\n", $sent);
        $this->assertStringEndsWith("Tickets: {$link}", $sent);

        $arabic = $this->pendingBooking('kiosk');
        $arabic->update(['locale' => 'ar']);
        $arabic->confirm();
        $this->assertSame("تذاكر {$arabic->booking_reference} ".route('booking.success', $arabic->booking_reference), MessageLog::where('type', 'tickets')->latest('id')->first()->message);
    }

    public function test_the_ticket_sms_settings_count_live_and_need_the_link(): void
    {
        $booking = $this->pendingBooking();
        $booking->confirm();
        $count = fn (string $text) => __('general_settings.fields.ticket_sms_text_count', [...SmsText::measure($text), 'example' => $text]);

        $page = $this->openSettingsAs('super_admin')
            ->assertSet('data.ticket_sms_text_en', __('booking.ticket_sms', locale: 'en'))
            ->assertSee($count($booking->ticketSms('en')))
            ->set('data.ticket_sms_text_en', 'Hi :reference')
            ->assertSee($count("Hi {$booking->booking_reference}"))
            ->call('save')
            ->assertHasErrors('data.ticket_sms_text_en');

        $page->set('data.ticket_sms_text_en', 'Hi :link')->call('save')->assertHasNoErrors();
        $this->assertSame('Hi '.route('booking.success', $booking->booking_reference), $booking->fresh()->ticketSms('en'));

        $page->set('data.ticket_sms_text_en', '')->call('save')->assertHasNoErrors();
        $this->assertStringStartsWith('Booking confirmed', $booking->fresh()->ticketSms('en'));
    }

    public function test_whatsapp_sends_only_the_message_by_default(): void
    {
        $this->connectWhatsApp();
        BookingSetting::set('ticket_message_enabled', 'true');

        $this->pendingBooking('kiosk')->confirm();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/message/sendText/main') && $request['number'] === '96891234567' && str_contains($request['text'], 'is confirmed.'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/message/sendMedia/'));
        $this->assertSame(1, MessageLog::where(['type' => 'tickets', 'channel' => 'whatsapp', 'status' => 'sent'])->count());
    }

    public function test_customer_gets_the_pdf_ticket_on_whatsapp_when_switched_on(): void
    {
        $this->connectWhatsApp();
        BookingSetting::set('ticket_message_enabled', 'true');
        BookingSetting::set('ticket_whatsapp_pdf_enabled', 'true');

        $this->pendingBooking('kiosk')->confirm();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/message/sendText/main') && $request['number'] === '96891234567');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/message/sendMedia/main')
            && $request['mediatype'] === 'document'
            && str_ends_with($request['fileName'], '.pdf')
            && str_starts_with(base64_decode($request['media']), '%PDF'));
        $this->assertSame(2, MessageLog::where(['type' => 'tickets', 'channel' => 'whatsapp', 'status' => 'sent'])->count());
    }

    #[DataProvider('ticketMessageCases')]
    public function test_phone_messages_follow_the_booking_source(string $source, ?array $sources, bool $hasEmail, string $emails, int $messages): void
    {
        Mail::fake();
        BookingSetting::set('ticket_message_enabled', 'true');
        BookingSetting::set('ticket_email_enabled', $emails);
        if ($sources !== null) {
            BookingSetting::set('ticket_message_sources', json_encode($sources));
        }
        $booking = $this->pendingBooking($source);
        if (! $hasEmail) {
            $booking->attendees()->update(['email' => '']);
        }

        $booking->fresh()->confirm();

        $this->assertSame($messages, MessageLog::where('type', 'tickets')->count());
        Mail::assertQueued(AllTickets::class, $hasEmail && $emails === 'true' ? 1 : 0);
    }

    public static function ticketMessageCases(): array
    {
        return [
            'online gets the email only' => ['online', null, true, 'true', 0],
            'online without an email gets the message' => ['online', null, false, 'true', 1],
            'online when ticket emails are off gets the message' => ['online', null, true, 'false', 1],
            'online when ticked' => ['online', ['online'], true, 'true', 1],
            'kiosk' => ['kiosk', null, true, 'true', 1],
            'admin' => ['admin', null, true, 'true', 1],
            'kiosk when nothing is ticked' => ['kiosk', [], true, 'true', 0],
            'a source that is not in the list' => ['access_point', [], true, 'true', 1],
        ];
    }

    #[DataProvider('ticketEmailSwitch')]
    public function test_ticket_email_follows_its_switch(?string $value, int $sent): void
    {
        Mail::fake();
        if ($value !== null) {
            BookingSetting::set('ticket_email_enabled', $value);
        }

        $this->pendingBooking()->confirm();

        Mail::assertQueued(AllTickets::class, $sent);
    }

    public static function ticketEmailSwitch(): array
    {
        return ['never set' => [null, 1], 'off' => ['false', 0]];
    }

    public function test_only_chosen_channels_are_sent(): void
    {
        Mail::fake();
        BookingSetting::set('ticket_message_enabled', 'true');

        $this->pendingBooking()->confirm(channels: ['message']);
        $this->assertSame(1, MessageLog::where('type', 'tickets')->count());
        Mail::assertNothingQueued();
        Mail::assertNothingSent();

        $this->pendingBooking()->confirm(channels: ['email']);
        $this->assertSame(1, MessageLog::where('type', 'tickets')->count());
        Mail::assertQueued(BookingConfirmation::class, 1);
        Mail::assertQueued(AllTickets::class, 1);

        $this->pendingBooking()->confirm(channels: []);
        $this->assertSame(1, MessageLog::where('type', 'tickets')->count());
        Mail::assertQueuedCount(2);
    }

    public function test_admin_alert_is_sent_whatever_the_ticket_channels(): void
    {
        Queue::fake([SendBookingAlert::class]);
        $this->enableAlerts();

        $this->pendingBooking()->confirm(channels: []);

        Queue::assertPushed(SendBookingAlert::class, 3);
    }

    #[DataProvider('ticketChannelSettings')]
    public function test_ticket_channels_follow_the_settings(string $messages, string $sms, string $emails, array $expected): void
    {
        BookingSetting::set('ticket_message_enabled', $messages);
        BookingSetting::set('otp_sms_fallback_enabled', $sms);
        BookingSetting::set('ticket_email_enabled', $emails);

        $this->assertSame($expected, MessagingSettings::ticketChannels());
    }

    public static function ticketChannelSettings(): array
    {
        return [
            'both' => ['true', 'true', 'true', ['message', 'email']],
            'message only' => ['true', 'true', 'false', ['message']],
            'email only' => ['false', 'true', 'true', ['email']],
            'neither' => ['false', 'true', 'false', []],
            'no way to send messages' => ['true', '0', 'true', ['email']],
        ];
    }

    private function openSettingsAs(string $roleName)
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->givePermissionTo(Permission::findOrCreate('View:GeneralSettings', 'web'));
        $this->actingAs(User::factory()->create()->assignRole($role));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return Livewire::test(GeneralSettings::class);
    }

    public function test_super_admin_saves_recipients_and_bad_ones_are_rejected(): void
    {
        $page = $this->openSettingsAs('super_admin')
            ->set('data.booking_alerts_enabled', true)
            ->set('data.booking_alert_whatsapp', ['123'])
            ->set('data.booking_alert_email', ['nope'])
            ->call('save')
            ->assertHasErrors(['data.booking_alert_whatsapp.0', 'data.booking_alert_email.0']);

        $page->set('data.booking_alert_whatsapp', ['9111 1111', '+96891111111'])
            ->set('data.booking_alert_email', ['boss@example.com'])
            ->set('data.booking_alert_sources', ['online'])
            ->set('data.ticket_whatsapp_pdf_enabled', true)
            ->assertSet('data.ticket_message_sources', ['kiosk', 'admin'])
            ->set('data.ticket_message_sources', ['kiosk'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(MessagingSettings::bookingAlertsEnabled());
        $this->assertTrue(MessagingSettings::whatsappTicketPdfsEnabled());
        $this->assertSame(['96891111111'], MessagingSettings::bookingAlertRecipients('whatsapp'));
        $this->assertSame(['boss@example.com'], MessagingSettings::bookingAlertRecipients('email'));
        $this->assertSame(['online'], MessagingSettings::bookingAlertSources());
        $this->assertSame(['kiosk'], MessagingSettings::ticketMessageSources());

        // Switching alerts off keeps the lists for next time.
        $page->set('data.booking_alerts_enabled', false)->call('save')->assertHasNoErrors();
        $this->assertFalse(MessagingSettings::bookingAlertsEnabled());
        $this->assertSame(['96891111111'], MessagingSettings::bookingAlertRecipients('whatsapp'));
    }

    public function test_other_roles_neither_see_nor_change_alerts(): void
    {
        $this->enableAlerts();

        $this->openSettingsAs('settings_test')
            ->assertDontSee(__('general_settings.sections.booking_alerts'))
            ->assertSet('data.booking_alert_email', [])
            ->assertDontSee('boss@example.com')
            ->set('data.booking_alert_email', ['intruder@example.com'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['boss@example.com'], MessagingSettings::bookingAlertRecipients('email'));
        $this->assertTrue(MessagingSettings::bookingAlertsEnabled());
    }
}
