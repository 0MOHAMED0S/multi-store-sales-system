<?php

namespace App\Services;

use App\DTOs\SaleResult;
use App\Enums\InvoiceStatus;
use App\Enums\PieceStatus;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\IdempotencyRaceException;
use App\Exceptions\PieceAlreadySoldException;
use App\Exceptions\PieceNotFoundException;
use App\Exceptions\StoreAccessException;
use App\Models\IdempotencyKey;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Piece;
use App\Models\Store;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class SaleService
{
    private const MAX_DEADLOCK_RETRIES = 8;

    public function __construct(
        private readonly TreasuryService $treasuryService,
    ) {}

    /**
     * Execute an atomic, idempotent store-scoped sale for the requested piece codes.
     *
     * @param  list<string>  $pieceCodes
     */
    public function execute(User $employee, array $pieceCodes, string $idempotencyKey): SaleResult
    {
        $store = $this->resolveActiveStore($employee);
        $canonicalCodes = self::canonicalizePieceCodes($pieceCodes);
        $requestHash = self::computeRequestHash($store->id, $canonicalCodes);

        // Fast-path check for sequential retries and post-restart replays.
        $existing = $this->findCompletedIdempotencyRecord($store->id, $idempotencyKey);
        if ($existing !== null) {
            return $this->resolveReplay($existing, $requestHash);
        }

        try {
            return $this->runWithDeadlockRetry(
                fn (): SaleResult => $this->attemptSaleTransaction(
                    $employee,
                    $store,
                    $canonicalCodes,
                    $idempotencyKey,
                    $requestHash,
                )
            );
        } catch (IdempotencyRaceException) {
            $committed = $this->waitForCommittedIdempotencyRecord($store->id, $idempotencyKey);

            if ($committed !== null) {
                return $this->resolveReplay($committed, $requestHash);
            }

            // Extremely rare fallback if the winning leader disappeared between 1062 and read.
            return $this->runWithDeadlockRetry(
                fn (): SaleResult => $this->attemptSaleTransaction(
                    $employee,
                    $store,
                    $canonicalCodes,
                    $idempotencyKey,
                    $requestHash,
                )
            );
        }
    }

    /**
     * Normalize and sort piece codes so different ordering yields the same canonical payload.
     *
     * @param  list<string>  $pieceCodes
     * @return list<string>
     */
    public static function canonicalizePieceCodes(array $pieceCodes): array
    {
        $normalized = array_map(
            static fn (string $code): string => strtolower(trim($code)),
            $pieceCodes,
        );

        $unique = array_values(array_unique($normalized));
        sort($unique, SORT_STRING);

        return $unique;
    }

    /**
     * @param  list<string>  $canonicalCodes
     */
    public static function computeRequestHash(int $storeId, array $canonicalCodes): string
    {
        return hash('sha256', json_encode([
            'store_id' => $storeId,
            'items' => $canonicalCodes,
        ], JSON_THROW_ON_ERROR));
    }

    private function resolveActiveStore(User $employee): Store
    {
        if (! $employee->is_active || $employee->store_id === null) {
            throw new StoreAccessException('Employee account is inactive or not assigned to any store.');
        }

        $employee->loadMissing('store');
        $store = $employee->store;

        if ($store === null || ! $store->is_active) {
            throw new StoreAccessException('Assigned store is missing or inactive.');
        }

        return $store;
    }

    /**
     * @param  list<string>  $canonicalCodes
     */
    private function attemptSaleTransaction(
        User $employee,
        Store $store,
        array $canonicalCodes,
        string $idempotencyKey,
        string $requestHash,
    ): SaleResult {
        return DB::transaction(function () use (
            $employee,
            $store,
            $canonicalCodes,
            $idempotencyKey,
            $requestHash,
        ): SaleResult {
            // 1. Claim the idempotency slot first so concurrent identical keys serialize at the DB row level
            //    without gap-lock deadlocks. Any rollback deletes this claim cleanly.
            try {
                $idempotencyRecord = IdempotencyKey::create([
                    'store_id' => $store->id,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                throw new IdempotencyRaceException($e);
            }

            // 2. Lock all requested pieces in deterministic ID order to prevent deadlocks regardless of input order.
            $pieces = Piece::query()
                ->where('store_id', $store->id)
                ->whereIn('code', $canonicalCodes)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // 3. Ensure every requested piece code exists in the employee's store.
            $foundCodes = $pieces
                ->map(static fn (Piece $piece): string => strtolower($piece->code))
                ->all();
            $missingCodes = array_values(array_diff($canonicalCodes, $foundCodes));

            if ($missingCodes !== []) {
                throw new PieceNotFoundException($missingCodes);
            }

            // 4. Ensure every locked piece is still available before creating any invoice state.
            $soldCodes = $pieces
                ->filter(static fn (Piece $piece): bool => ! $piece->isAvailable())
                ->map(static fn (Piece $piece): string => $piece->code)
                ->values()
                ->all();

            if ($soldCodes !== []) {
                throw new PieceAlreadySoldException($soldCodes);
            }

            // 5. Compute exact monetary total and allocate a gap-free per-store invoice number.
            $total = '0.00';
            foreach ($pieces as $piece) {
                $total = bcadd($total, (string) $piece->price, 2);
            }

            $lockedStore = Store::query()
                ->whereKey($store->id)
                ->lockForUpdate()
                ->firstOrFail();

            $nextSeq = $lockedStore->last_invoice_seq + 1;
            $lockedStore->last_invoice_seq = $nextSeq;
            $lockedStore->save();

            $now = now();
            $invoiceNumber = $lockedStore->formatInvoiceNumber($nextSeq);

            // 6. Write the invoice header.
            $invoice = Invoice::create([
                'store_id' => $lockedStore->id,
                'employee_id' => $employee->id,
                'invoice_number' => $invoiceNumber,
                'status' => InvoiceStatus::Paid,
                'currency' => $lockedStore->currency,
                'subtotal' => $total,
                'total' => $total,
                'items_count' => $pieces->count(),
                'issued_at' => $now,
            ]);

            // 7. Write invoice line items and transition piece statuses to sold.
            foreach ($pieces as $piece) {
                $unitPrice = bcadd((string) $piece->price, '0', 2);

                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'store_id' => $lockedStore->id,
                    'piece_id' => $piece->id,
                    'piece_code' => $piece->code,
                    'piece_name' => $piece->name,
                    'unit_price' => $unitPrice,
                    'quantity' => 1,
                    'line_total' => $unitPrice,
                ]);

                $piece->status = PieceStatus::Sold;
                $piece->sold_at = $now;
                $piece->save();
            }

            // 8. Record the treasury cash-in movement inside the same transaction.
            //    If this fails for any reason, Laravel rolls back steps 1-7 atomically.
            $movement = $this->treasuryService->recordSaleMovement(
                $invoice,
                $lockedStore->id,
                $employee->id,
                $total,
            );

            $invoice->load(['store', 'employee', 'items']);
            $invoice->setRelation('treasuryMovement', $movement);

            // 9. Persist idempotency completion inside the same transaction for cross-instance & post-restart replay.
            $idempotencyRecord->update([
                'invoice_id' => $invoice->id,
                'response_status' => 201,
                'response_body' => [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'store_code' => $lockedStore->code,
                    'total' => $total,
                    'items' => $canonicalCodes,
                ],
            ]);

            return new SaleResult($invoice, replayed: false);
        });
    }

    private function findCompletedIdempotencyRecord(int $storeId, string $idempotencyKey): ?IdempotencyKey
    {
        return IdempotencyKey::query()
            ->where('store_id', $storeId)
            ->where('idempotency_key', $idempotencyKey)
            ->whereNotNull('invoice_id')
            ->first();
    }

    private function waitForCommittedIdempotencyRecord(int $storeId, string $idempotencyKey): ?IdempotencyKey
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $record = $this->findCompletedIdempotencyRecord($storeId, $idempotencyKey);
            if ($record !== null) {
                return $record;
            }

            usleep(10_000);
        }

        return null;
    }

    private function resolveReplay(IdempotencyKey $record, string $requestHash): SaleResult
    {
        if (! hash_equals($record->request_hash, $requestHash)) {
            throw new IdempotencyConflictException(
                'Idempotency-Key was already used with a different set of pieces.',
                [
                    'idempotency_key' => $record->idempotency_key,
                    'invoice_number' => $record->response_body['invoice_number'] ?? null,
                ],
            );
        }

        $invoice = Invoice::query()
            ->with(['store', 'employee', 'items', 'treasuryMovement'])
            ->findOrFail($record->invoice_id);

        return new SaleResult($invoice, replayed: true);
    }

    /**
     * Retry transient database deadlocks or lock-wait timeouts with jittered backoff.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function runWithDeadlockRetry(Closure $callback): mixed
    {
        $attempt = 0;

        while (true) {
            try {
                return $callback();
            } catch (QueryException $e) {
                $attempt++;
                if ($attempt >= self::MAX_DEADLOCK_RETRIES || ! $this->isTransientLockError($e)) {
                    throw $e;
                }

                usleep(random_int(5_000, 25_000) * $attempt);
            }
        }
    }

    private function isTransientLockError(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $message = strtolower($e->getMessage());

        if ($sqlState === '40001' || in_array($driverCode, [1205, 1213], true)) {
            return true;
        }

        return str_contains($message, 'deadlock') || str_contains($message, 'database is locked');
    }
}
