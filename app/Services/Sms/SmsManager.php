<?php

namespace App\Services\Sms;

use App\Models\MessageLog;
use App\Services\Messaging\OtpService;
use App\Services\Sms\Gateways\LogSmsGateway;
use App\Services\Sms\Gateways\PhoneSmsGateway;
use App\Services\Sms\Gateways\TamimahSmsGateway;
use App\Support\MessagingSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The one way the app sends an SMS: picks the gateway chosen in General Settings → Messaging,
 * keeps a log of every attempt, and never lets a failing gateway break the caller.
 *
 * Drivers: "tamimah" and "phone" (real messages), "phone_agent" (real messages, queued in the message
 * log until the laptop script in sms-agent/ sends them through the phone), "log" (development: to the
 * application log), "demo" (nothing is sent; the game shows the code on screen, for presentations).
 */
class SmsManager
{
    public const TAMIMAH = 'tamimah';

    public const PHONE = 'phone';

    public const PHONE_AGENT = 'phone_agent';

    private const AGENT_SEEN = 'sms_agent_seen_at';

    public const LOG = 'log';

    public const DEMO = 'demo';

    /** @return array<string, string> driver => label, for the settings form */
    public static function driverOptions(): array
    {
        $options = [
            self::TAMIMAH => 'Tamimah Telecom',
            self::PHONE_AGENT => __('general_settings.fields.sms_driver_phone_agent'),
            self::PHONE => __('general_settings.fields.sms_driver_phone'),
        ];

        if (! app()->isProduction()) {
            $options[self::LOG] = 'Log (development)';
            $options[self::DEMO] = 'Demo (code shown on screen)';
        }

        return $options;
    }

    /**
     * The chosen driver. On a live site only real messages: "demo" hands the code to whoever asks,
     * so anyone could verify any phone; "log" writes codes to the log.
     */
    public function driver(): ?string
    {
        $driver = MessagingSettings::smsDriver();

        return array_key_exists($driver, self::driverOptions()) ? $driver : null;
    }

    public function isDemo(): bool
    {
        return $this->driver() === self::DEMO;
    }

    private function gateway(): ?SmsGateway
    {
        return match ($this->driver()) {
            self::TAMIMAH => app(TamimahSmsGateway::class),
            self::PHONE, self::PHONE_AGENT => app(PhoneSmsGateway::class),
            self::LOG => app(LogSmsGateway::class),
            default => null,
        };
    }

    public static function markAgentSeen(): void
    {
        Cache::forever(self::AGENT_SEEN, now()->getTimestamp());
    }

    /** When the laptop script last asked for messages. */
    public static function agentSeenAt(): ?Carbon
    {
        $seen = Cache::get(self::AGENT_SEEN);

        return $seen ? Carbon::createFromTimestamp($seen, config('app.timezone')) : null;
    }

    /** Whether a message can actually reach a phone (the demo driver shows the code instead). */
    public function canSend(): bool
    {
        return $this->isDemo() || ($this->gateway()?->isConfigured() ?? false);
    }

    /**
     * @param  string  $type  what the message is for (otp, game_award, test...), for the log
     * @param  bool  $sensitive  keep the text out of the log (one-time codes)
     */
    public function send(string $to, string $message, string $type, bool $sensitive = false): SmsResult
    {
        $gateway = $this->gateway();
        $queued = false;

        if ($this->isDemo()) {
            $result = new SmsResult(true, 'demo', null, ['note' => 'demo driver: nothing was sent']);
        } elseif (! $gateway || ! $gateway->isConfigured()) {
            $result = SmsResult::failed('No SMS gateway is set up.');
        } elseif ($this->driver() === self::PHONE_AGENT) {
            // A one-time code is useless late: refuse it now, so the customer is told, when no laptop is there.
            $queued = ! $sensitive || self::agentSeenAt()?->gt(now()->subMinute());
            $result = $queued ? new SmsResult(true) : SmsResult::failed('The SMS laptop is not connected.');
        } else {
            try {
                $result = $gateway->send($to, $message);
            } catch (Throwable $e) {
                $result = SmsResult::failed('SMS gateway error: '.$e->getMessage());
            }
        }

        $log = MessageLog::create([
            'channel' => 'sms',
            'type' => $type,
            'recipient' => $to,
            'status' => match (true) {
                $queued => MessageLog::STATUS_QUEUED,
                $result->ok => MessageLog::STATUS_SENT,
                default => MessageLog::STATUS_FAILED,
            },
            'message' => $sensitive ? null : $message,
            'provider_reference' => $result->reference,
            'error' => $result->error,
            'response' => $result->response ?: null,
            'queued_text' => $queued ? $message : null,
            'expires_at' => $queued ? ($sensitive ? now()->addMinutes(OtpService::TTL_MINUTES) : now()->addDay()) : null,
        ]);

        return $queued ? new SmsResult(true, queuedLogId: $log->id) : $result;
    }
}
