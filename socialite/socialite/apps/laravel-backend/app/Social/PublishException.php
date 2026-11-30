<?php

namespace App\Social;

use RuntimeException;

class PublishException extends RuntimeException
{
    /**
     * $pending: the provider accepted the post and is still processing it, so
     * the scheduler checks again without publishing again. $disconnect: the
     * provider refused the channel's authorization for good; it needs a
     * reconnect before anything else can be published. $refresh: the provider
     * refused the access token, so a renewed token may succeed (NestJS
     * RefreshToken: refresh, then run the action again).
     */
    public function __construct(
        string $message,
        public readonly bool $retryable = true,
        public readonly int $retryAfter = 0,
        public readonly bool $pending = false,
        public readonly bool $disconnect = false,
        public readonly bool $refresh = false,
    ) {
        parent::__construct($message);
    }
}
