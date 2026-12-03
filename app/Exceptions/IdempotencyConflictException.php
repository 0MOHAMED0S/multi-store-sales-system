<?php

namespace App\Exceptions;

class IdempotencyConflictException extends DomainException
{
    public function __construct(
        string $message = 'Idempotency-Key was already used with a different set of pieces.',
        array $details = [],
    ) {
        parent::__construct($message, 409, 'IDEMPOTENCY_CONFLICT', $details);
    }
}
