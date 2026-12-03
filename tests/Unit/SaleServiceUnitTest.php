<?php

namespace Tests\Unit;

use App\Enums\PieceStatus;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Piece;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\SaleService;
use App\Services\TreasuryService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SaleServiceUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_canonicalize_piece_codes_normalizes_and_sorts_consistently(): void
    {
        $a = SaleService::canonicalizePieceCodes([' p2 ', 'P1']);
        $b = SaleService::canonicalizePieceCodes(['p1', 'p2']);

        $this->assertSame(['p1', 'p2'], $a);
        $this->assertSame($a, $b);
        $this->assertSame(
            SaleService::computeRequestHash(1, $a),
            SaleService::computeRequestHash(1, $b),
        );
        $this->assertNotSame(
            SaleService::computeRequestHash(1, $a),
            SaleService::computeRequestHash(2, $a),
        );
    }

    public function test_unexpected_exception_in_treasury_after_invoice_write_rolls_back_completely_and_allows_retry(): void
    {
        $this->seed(DatabaseSeeder::class);

        $store = Store::where('code', 'a')->firstOrFail();
        $employee = User::where('employee_code', 'EMP-A1')->firstOrFail();
        $sawWrittenInvoiceInsideTransaction = false;

        $mockTreasuryService = Mockery::mock(TreasuryService::class);
        $mockTreasuryService
            ->shouldReceive('recordSaleMovement')
            ->once()
            ->andReturnUsing(function (Invoice $invoice) use (&$sawWrittenInvoiceInsideTransaction, $store): TreasuryMovement {
                // Confirm invoice, invoice items, and piece status updates already happened inside the open TX.
                $sawWrittenInvoiceInsideTransaction =
                    Invoice::whereKey($invoice->id)->exists()
                    && InvoiceItem::where('invoice_id', $invoice->id)->count() === 2
                    && Piece::forStore($store->id)->where('status', PieceStatus::Sold->value)->count() === 2;

                throw new RuntimeException('Simulated treasury write crash before commit');
            });

        $saleServiceWithFault = new SaleService($mockTreasuryService);

        try {
            $saleServiceWithFault->execute($employee, ['p1', 'p2'], 'unit-rollback-key');
            $this->fail('Expected simulated treasury exception was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated treasury write crash before commit', $e->getMessage());
        }

        $this->assertTrue($sawWrittenInvoiceInsideTransaction);

        // Verify 100% rollback across every table.
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
        $this->assertDatabaseCount('treasury_movements', 0);
        $this->assertDatabaseCount('idempotency_keys', 0);
        $this->assertSame(0, $store->fresh()->last_invoice_seq);
        $this->assertSame('0.00', (string) Treasury::where('store_id', $store->id)->firstOrFail()->balance);

        $pieces = Piece::forStore($store->id)->orderBy('code')->get();
        $this->assertCount(2, $pieces);
        $this->assertTrue($pieces->every(fn (Piece $p): bool => $p->status === PieceStatus::Available && $p->sold_at === null));

        // Now resolve the issue and retry with the EXACT same idempotency key -> must succeed!
        $healthySaleService = app(SaleService::class);
        $result = $healthySaleService->execute($employee, ['p1', 'p2'], 'unit-rollback-key');

        $this->assertFalse($result->replayed);
        $this->assertSame('INV-A-000001', $result->invoice->invoice_number);
        $this->assertSame('30000.00', (string) $result->invoice->total);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_items', 2);
        $this->assertDatabaseCount('treasury_movements', 1);
        $this->assertSame('30000.00', (string) Treasury::where('store_id', $store->id)->firstOrFail()->balance);
    }
}
