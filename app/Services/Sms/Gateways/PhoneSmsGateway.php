<?php

namespace App\Services\Sms\Gateways;

use App\Services\Sms\SmsGateway;
use App\Services\Sms\SmsResult;
use App\Support\MessagingSettings;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * A mobile phone running an "SMS Gateway API" app, which sends from its own SIM. The phone is
 * reached at the address in the settings, so the server must be on its network (or a VPN to it).
 */
class PhoneSmsGateway implements SmsGateway
{
    public function isConfigured(): bool
    {
        return MessagingSettings::smsPhoneUrl() !== '';
    }

    public function send(string $to, string $message): SmsResult
    {
        try {
            // A short connect timeout: a phone that is off or has a new address must not hold up the caller.
            $response = Http::connectTimeout(5)->timeout(15)->acceptJson()
                ->post(MessagingSettings::smsPhoneUrl().'/send-sms', ['to' => '+'.$to, 'message' => $message]);
        } catch (Throwable $e) {
            return SmsResult::failed('Could not reach the phone: '.$e->getMessage());
        }

        $answer = $response->json();
        $answer = is_array($answer) ? $answer : ['raw' => mb_substr($response->body(), 0, 500)];

        if (! $response->successful() || ($answer['status'] ?? null) !== 'sent') {
            $reason = is_string($answer['error'] ?? null) ? $answer['error'] : "HTTP {$response->status()}";

            return SmsResult::failed("The phone did not send the message: {$reason}", $answer);
        }

        return new SmsResult(true, isset($answer['id']) ? (string) $answer['id'] : null, null, $answer);
    }
}
