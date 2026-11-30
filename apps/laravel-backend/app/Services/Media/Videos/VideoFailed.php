<?php

namespace App\Services\Media\Videos;

use RuntimeException;

/**
 * A reason retrying can't change. The message is written for the customer and
 * the code is the HTTP status an API caller answers with.
 */
class VideoFailed extends RuntimeException
{
    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message, $status);
    }
}
