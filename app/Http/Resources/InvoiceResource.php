<?php

namespace App\Http\Resources;

use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Invoice
 */
class InvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number,
            'status' => $this->status?->value ?? $this->status,
            'currency' => $this->currency,
            'subtotal' => (string) $this->subtotal,
            'total' => (string) $this->total,
            'items_count' => $this->items_count,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'store' => new StoreResource($this->whenLoaded('store')),
            'employee' => new EmployeeResource($this->whenLoaded('employee')),
            'items' => InvoiceItemResource::collection($this->whenLoaded('items')),
            'treasury_movement' => new TreasuryMovementResource($this->whenLoaded('treasuryMovement')),
        ];
    }
}
