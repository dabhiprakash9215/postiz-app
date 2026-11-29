<?php

namespace App\Social;

use RuntimeException;

class PublishException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = true, public readonly int $retryAfter = 0)
    {
        parent::__construct($message);
    }
}
