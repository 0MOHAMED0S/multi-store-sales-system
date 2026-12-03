<?php

namespace App\Exceptions;

class StoreAccessException extends DomainException
{
    public function __construct(
        string $message = 'Authenticated employee does not belong to an active store.',
        array $details = [],
    ) {
        parent::__construct($message, 403, 'STORE_ACCESS_DENIED', $details);
    }
}
