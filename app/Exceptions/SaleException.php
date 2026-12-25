<?php

namespace App\Exceptions;

use Exception;

// A sale staff can fix or retry; the message is safe to show them.
class SaleException extends Exception
{
    public function __construct(public readonly string $reason, ?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? __("access_point.errors.{$reason}", $replace));
    }
}
