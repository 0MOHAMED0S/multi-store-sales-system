<?php

namespace App\Http\Resources;

use App\Models\TreasuryMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TreasuryMovement
 */
class TreasuryMovementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'treasury_id' => $this->treasury_id,
            'store_id' => $this->store_id,
            'invoice_id' => $this->invoice_id,
            'employee_id' => $this->employee_id,
            'direction' => $this->direction?->value ?? $this->direction,
            'type' => $this->type?->value ?? $this->type,
            'amount' => (string) $this->amount,
            'balance_before' => (string) $this->balance_before,
            'balance_after' => (string) $this->balance_after,
            'description' => $this->description,
            'recorded_at' => $this->recorded_at?->toIso8601String(),
        ];
    }
}
