<?php

namespace App\Exceptions;

class TreasuryUnavailableException extends DomainException
{
    public function __construct(
        string $message = 'Store treasury is currently unavailable to record movements.',
        array $details = [],
    ) {
        parent::__construct($message, 422, 'TREASURY_UNAVAILABLE', $details);
    }
}
