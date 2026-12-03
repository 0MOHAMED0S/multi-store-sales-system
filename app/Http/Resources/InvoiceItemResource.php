<?php

namespace App\Http\Resources;

use App\Models\InvoiceItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InvoiceItem
 */
class InvoiceItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'piece_id' => $this->piece_id,
            'piece_code' => $this->piece_code,
            'piece_name' => $this->piece_name,
            'unit_price' => (string) $this->unit_price,
            'quantity' => $this->quantity,
            'line_total' => (string) $this->line_total,
        ];
    }
}
