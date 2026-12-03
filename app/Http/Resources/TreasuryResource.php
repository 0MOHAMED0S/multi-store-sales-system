<?php

namespace App\Http\Resources;

use App\Models\Treasury;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Treasury
 */
class TreasuryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'store_id' => $this->store_id,
            'name' => $this->name,
            'currency' => $this->currency,
            'balance' => (string) $this->balance,
            'status' => $this->status?->value ?? $this->status,
            'store' => new StoreResource($this->whenLoaded('store')),
            'movements' => TreasuryMovementResource::collection($this->whenLoaded('movements')),
        ];
    }
}
