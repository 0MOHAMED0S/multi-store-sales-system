<?php

namespace App\DTOs;

use App\Models\Invoice;

final readonly class SaleResult
{
    public function __construct(
        public Invoice $invoice,
        public bool $replayed,
    ) {}
}
