<?php

namespace App\Exceptions;

class PieceNotFoundException extends DomainException
{
    /**
     * @param  list<string>  $missingCodes
     */
    public function __construct(array $missingCodes)
    {
        parent::__construct(
            'One or more requested pieces do not exist in this store: '.implode(', ', $missingCodes).'.',
            422,
            'PIECE_NOT_FOUND',
            ['missing_codes' => $missingCodes],
        );
    }
}
