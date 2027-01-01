<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One WhatsApp or SMS message the app tried to send to a customer, sent or failed. An SMS that
 * goes through the laptop script (sms-agent/) starts as "queued" and is settled when it reports back.
 */
class MessageLog extends Model
{
    public const STATUS_QUEUED = 'queued';

    /** The laptop has it; it is never handed out again unless the laptop says the phone was not reached. */
    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /** Nobody fetched it in time. */
    public const STATUS_EXPIRED = 'expired';

    /** Handed over, but nobody knows whether it went out. Not resent, so nobody gets it twice. */
    public const STATUS_UNKNOWN = 'unknown';

    /** Did not go out, and staff sent it again: the new try has its own row. */
    public const STATUS_RETRIED = 'retried';

    public const RETRYABLE = [self::STATUS_FAILED, self::STATUS_EXPIRED, self::STATUS_UNKNOWN];

    protected $fillable = [
        'channel',
        'type',
        'recipient',
        'status',
        'message',
        'provider_reference',
        'error',
        'response',
        'booking_id',
        'queued_text',
        'expires_at',
        'claimed_at',
    ];

    protected $hidden = ['queued_text'];

    protected $casts = [
        'response' => 'array',
        'queued_text' => 'encrypted',
        'expires_at' => 'datetime',
        'claimed_at' => 'datetime',
    ];

    /** The booking whose tickets this message carries, when staff may be waiting to hear how it went. */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function succeeded(): bool
    {
        return $this->status === self::STATUS_SENT;
    }

    /** An SMS staff may send again. One-time codes have no text here, and are useless late. */
    public function canRetry(): bool
    {
        return $this->channel === 'sms' && filled($this->message) && in_array($this->status, self::RETRYABLE, true);
    }

    /** The end of a queued message: drops its text and tells the booking how it went. */
    public function settle(string $status, ?string $error = null, ?string $reference = null): void
    {
        $this->update(['status' => $status, 'error' => $error, 'provider_reference' => $reference, 'queued_text' => null]);
        $this->booking?->recordTicketSend('message', $this->succeeded());
    }

    /** Gives up on messages nobody fetched in time, and on those the laptop never reported back on. */
    public static function settleStale(): void
    {
        // Locked, so a report arriving at the same moment is not overwritten.
        DB::transaction(function () {
            static::where('status', self::STATUS_QUEUED)->where('expires_at', '<=', now())->lockForUpdate()
                ->eachById(fn (self $log) => $log->settle(self::STATUS_EXPIRED, 'The SMS laptop did not send it in time.'));

            static::where('status', self::STATUS_SENDING)->where('claimed_at', '<', now()->subMinutes(2))->lockForUpdate()
                ->eachById(fn (self $log) => $log->settle(self::STATUS_UNKNOWN, 'The SMS laptop did not report back; the message may have been sent.'));
        });
    }
}
