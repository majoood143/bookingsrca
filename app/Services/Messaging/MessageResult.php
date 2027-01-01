<?php

namespace App\Services\Messaging;

/** How a customer message went out (or why it did not). */
final class MessageResult
{
    public const WHATSAPP = 'whatsapp';

    public const SMS = 'sms';

    public function __construct(
        public readonly bool $ok,
        public readonly ?string $channel = null,
        public readonly ?string $error = null,
        /** sent through the demo SMS driver: nothing reached the phone */
        public readonly bool $demo = false,
        /** the message log row, when the SMS only waits for the laptop script so far */
        public readonly ?int $queuedLogId = null,
    ) {}

    public static function failed(string $error): self
    {
        return new self(false, null, $error);
    }
}
