<?php

namespace App\Models;

use App\Enums\TreasuryMovementDirection;
use App\Enums\TreasuryMovementType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TreasuryMovement extends Model
{
    protected $fillable = [
        'treasury_id',
        'store_id',
        'invoice_id',
        'employee_id',
        'direction',
        'type',
        'amount',
        'balance_before',
        'balance_after',
        'description',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'direction' => TreasuryMovementDirection::class,
            'type' => TreasuryMovementType::class,
            'amount' => 'decimal:2',
            'balance_before' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'recorded_at' => 'datetime',
        ];
    }

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function scopeForStore(Builder $query, int $storeId): Builder
    {
        return $query->where('store_id', $storeId);
    }
}
