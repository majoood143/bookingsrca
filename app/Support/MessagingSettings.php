<?php

namespace App\Support;

use App\Models\BookingSetting;
use Illuminate\Support\Facades\Crypt;

/**
 * Customer messaging, as set in General Settings → Messaging: WhatsApp on/off and its sending
 * instance, and the SMS fallback (on/off, gateway, credentials). The Evolution API URL and key
 * are not here: the WhatsApp plugin reads them from .env (EVOLUTION_*).
 */
final class MessagingSettings
{
    public const ALERT_CHANNELS = ['whatsapp', 'sms', 'email'];

    public const ALERT_SOURCES = ['online', 'kiosk', 'access_point', 'pos', 'admin'];

    /** Sources whose customers can be left to email; at an access point staff choose per sale. */
    public const TICKET_MESSAGE_SOURCES = ['online', 'kiosk', 'admin'];

    public static function whatsappEnabled(): bool
    {
        return (bool) BookingSetting::get('whatsapp_enabled', false);
    }

    /** The plugin's instance id (a UUID), or null to use the first connected instance. */
    public static function whatsappInstanceId(): ?string
    {
        $id = trim((string) BookingSetting::get('whatsapp_instance_id', ''));

        return $id === '' ? null : $id;
    }

    public static function smsFallbackEnabled(): bool
    {
        return (bool) BookingSetting::get('otp_sms_fallback_enabled', false);
    }

    public static function smsDriver(): string
    {
        return (string) BookingSetting::get('sms_driver', '');
    }

    /** Address of the phone that sends SMS from its own SIM, without a trailing slash; '' when unset. */
    public static function smsPhoneUrl(): string
    {
        return rtrim((string) BookingSetting::get('sms_phone_url', ''), '/');
    }

    /** Whether admins are told about each confirmed booking. */
    public static function bookingAlertsEnabled(): bool
    {
        return filter_var(BookingSetting::get('booking_alerts_enabled', false), FILTER_VALIDATE_BOOL);
    }

    /** @return list<string> who gets booking alerts on a channel (one of ALERT_CHANNELS) */
    public static function bookingAlertRecipients(string $channel): array
    {
        return self::list("booking_alert_{$channel}", []);
    }

    /** @return list<string> the booking sources that trigger an alert; all until chosen */
    public static function bookingAlertSources(): array
    {
        return self::list('booking_alert_sources', self::ALERT_SOURCES);
    }

    /** Whether customers get their tickets by email once confirmed. */
    public static function ticketEmailsEnabled(): bool
    {
        return filter_var(BookingSetting::get('ticket_email_enabled', true), FILTER_VALIDATE_BOOL);
    }

    /** Whether customers get their tickets on their phone (WhatsApp, else SMS) once confirmed. */
    public static function ticketMessagesEnabled(): bool
    {
        return filter_var(BookingSetting::get('ticket_message_enabled', false), FILTER_VALIDATE_BOOL);
    }

    /** @return list<string> the booking sources whose customers get a phone message even when they get the email */
    public static function ticketMessageSources(): array
    {
        return self::list('ticket_message_sources', ['kiosk', 'admin']);
    }

    /** Whether the PDF tickets follow the WhatsApp message. */
    public static function whatsappTicketPdfsEnabled(): bool
    {
        return filter_var(BookingSetting::get('ticket_whatsapp_pdf_enabled', false), FILTER_VALIDATE_BOOL);
    }

    /** @return list<string> the ways staff can send tickets now: 'message' (WhatsApp / SMS), 'email' */
    public static function ticketChannels(): array
    {
        return array_keys(array_filter([
            'message' => self::ticketMessagesEnabled() && (self::whatsappEnabled() || self::smsFallbackEnabled()),
            'email' => self::ticketEmailsEnabled(),
        ]));
    }

    private static function list(string $key, array $default): array
    {
        $stored = json_decode((string) BookingSetting::get($key, ''), true);

        return is_array($stored) ? array_values($stored) : $default;
    }

    public static function get(string $key, mixed $default = ''): mixed
    {
        return BookingSetting::get($key, $default);
    }

    /** A stored secret (encrypted at rest); empty when unset or unreadable after an APP_KEY change. */
    public static function secret(string $key): string
    {
        $stored = (string) BookingSetting::get($key, '');

        if ($stored === '') {
            return '';
        }

        return (string) rescue(fn () => Crypt::decryptString($stored), '', false);
    }

    public static function encryptSecret(string $plain): string
    {
        return $plain === '' ? '' : Crypt::encryptString($plain);
    }
}
