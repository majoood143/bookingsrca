<?php

namespace App\Http\Controllers;

use App\Models\BookingSetting;
use App\Models\MessageLog;
use App\Services\Sms\SmsManager;
use App\Support\MessagingSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// Polled by the laptop script (sms-agent/sms-agent.php) over HTTPS. The live site cannot reach the
// phone on its private network, so the script fetches each SMS, sends it through the phone and reports back.
class SmsAgentController extends Controller
{
    /** The laptop never reached the phone, so the message goes back in the queue. */
    private const RETRY = 'retry';

    public function next(Request $request): JsonResponse
    {
        $this->authorizeAgent($request);
        SmsManager::markAgentSeen();

        $phoneUrl = MessagingSettings::smsPhoneUrl();

        $log = $phoneUrl === '' ? null : DB::transaction(function () {
            // The first to expire goes first, so one-time codes do not wait behind other messages.
            $log = MessageLog::where('status', MessageLog::STATUS_QUEUED)
                ->where('expires_at', '>', now())
                ->orderBy('expires_at')->orderBy('id')
                ->lockForUpdate()
                ->first();

            $log?->update(['status' => MessageLog::STATUS_SENDING, 'claimed_at' => now()]);

            return $log;
        });

        if (! $log) {
            return response()->json(null, 204);
        }

        return response()->json([
            'id' => $log->id,
            'phone_url' => $phoneUrl,
            'to' => '+'.$log->recipient,
            'message' => $log->queued_text,
        ]);
    }

    public function ack(Request $request, int $id): JsonResponse
    {
        $this->authorizeAgent($request);

        $data = $request->validate([
            'status' => ['required', Rule::in([MessageLog::STATUS_SENT, MessageLog::STATUS_FAILED, MessageLog::STATUS_UNKNOWN, self::RETRY])],
            'error' => 'nullable|string|max:2000',
            'reference' => 'nullable|string|max:255',
        ]);

        DB::transaction(function () use ($id, $data) {
            // A late answer still corrects "unknown"; a repeated one finds nothing left to do.
            $log = MessageLog::whereIn('status', [MessageLog::STATUS_SENDING, MessageLog::STATUS_UNKNOWN])->lockForUpdate()->find($id);

            if ($data['status'] !== self::RETRY) {
                $log?->settle($data['status'], $data['error'] ?? null, $data['reference'] ?? null);
            } elseif ($log?->status === MessageLog::STATUS_SENDING) {
                $log->update(['status' => MessageLog::STATUS_QUEUED, 'claimed_at' => null, 'error' => $data['error'] ?? null]);
            }
        });

        return response()->json(['ok' => true]);
    }

    private function authorizeAgent(Request $request): void
    {
        $token = (string) BookingSetting::get('sms_agent_token', '');

        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401, 'Invalid or missing agent token.');
    }
}
