<?php

namespace App\Services\Media\Clipping;

use RuntimeException;

/**
 * A reason retrying can't change (private video, no minutes left, no speech):
 * the workflow stops and the message is what the customer reads.
 */
class ClippingStop extends RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct(mb_substr($message, 0, 2000));
    }
}
