<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Store extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'currency',
        'last_invoice_seq',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'last_invoice_seq' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function employees(): HasMany
    {
        return $this->hasMany(User::class, 'store_id');
    }

    public function pieces(): HasMany
    {
        return $this->hasMany(Piece::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function treasury(): HasOne
    {
        return $this->hasOne(Treasury::class);
    }

    public function treasuryMovements(): HasMany
    {
        return $this->hasMany(TreasuryMovement::class);
    }

    public function idempotencyKeys(): HasMany
    {
        return $this->hasMany(IdempotencyKey::class);
    }

    /**
     * Format a sequential per-store invoice number (e.g. INV-A-000001).
     */
    public function formatInvoiceNumber(int $sequence): string
    {
        return sprintf('INV-%s-%06d', strtoupper($this->code), $sequence);
    }
}
