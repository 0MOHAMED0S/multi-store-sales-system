<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class IdempotencyRaceException extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('Concurrent idempotency key collision detected.', 0, $previous);
    }
}
