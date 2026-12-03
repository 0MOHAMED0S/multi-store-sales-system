<?php

namespace App\Services;

use App\Enums\TreasuryMovementDirection;
use App\Enums\TreasuryMovementType;
use App\Exceptions\TreasuryUnavailableException;
use App\Models\Invoice;
use App\Models\Treasury;
use App\Models\TreasuryMovement;

class TreasuryService
{
    /**
     * Lock the store treasury, credit the balance, and append an immutable movement.
     *
     * Must be invoked inside an active database transaction so any failure rolls back
     * the invoice, invoice items, and piece status transitions atomically.
     */
    public function recordSaleMovement(
        Invoice $invoice,
        int $storeId,
        int $employeeId,
        string $amount,
    ): TreasuryMovement {
        $treasury = Treasury::query()
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->first();

        if ($treasury === null || ! $treasury->isActive()) {
            throw new TreasuryUnavailableException(
                'Store treasury is frozen or unavailable; sale transaction rolled back.',
                [
                    'store_id' => $storeId,
                    'treasury_status' => $treasury?->status?->value ?? 'missing',
                ],
            );
        }

        $normalizedAmount = bcadd($amount, '0', 2);
        if (bccomp($normalizedAmount, '0.00', 2) <= 0) {
            throw new TreasuryUnavailableException(
                'Treasury movement amount must be positive.',
                ['amount' => $normalizedAmount],
            );
        }

        $balanceBefore = bcadd((string) $treasury->balance, '0', 2);
        $balanceAfter = bcadd($balanceBefore, $normalizedAmount, 2);

        $treasury->balance = $balanceAfter;
        $treasury->save();

        return TreasuryMovement::create([
            'treasury_id' => $treasury->id,
            'store_id' => $storeId,
            'invoice_id' => $invoice->id,
            'employee_id' => $employeeId,
            'direction' => TreasuryMovementDirection::In,
            'type' => TreasuryMovementType::Sale,
            'amount' => $normalizedAmount,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'description' => "Sale invoice {$invoice->invoice_number}",
            'recorded_at' => $invoice->issued_at,
        ]);
    }
}
