<?php

namespace App\Enums;

enum TreasuryStatus: string
{
    case Active = 'active';
    case Frozen = 'frozen';
}
