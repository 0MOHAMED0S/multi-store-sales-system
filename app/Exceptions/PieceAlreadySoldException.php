<?php

namespace App\Exceptions;

class PieceAlreadySoldException extends DomainException
{
    /**
     * @param  list<string>  $soldCodes
     */
    public function __construct(array $soldCodes)
    {
        parent::__construct(
            'One or more requested pieces are already sold: '.implode(', ', $soldCodes).'.',
            409,
            'PIECE_ALREADY_SOLD',
            ['sold_codes' => $soldCodes],
        );
    }
}
