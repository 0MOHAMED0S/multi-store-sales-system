<?php

namespace Tests\Feature;

use App\Enums\PieceStatus;
use App\Enums\TreasuryStatus;
use App\Models\Invoice;
use App\Models\Piece;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SaleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_employee_sells_p1_and_p2_in_single_invoice_and_transaction(): void
    {
        $response = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'sale-key-001')
            ->postJson('/api/sales', [
                'items' => ['p1', 'p2'],
            ]);

        $response
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'false')
            ->assertJsonPath('data.invoice_number', 'INV-A-000001')
            ->assertJsonPath('data.total', '30000.00')
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonPath('data.store.code', 'a')
            ->assertJsonPath('data.treasury_movement.amount', '30000.00')
            ->assertJsonPath('data.treasury_movement.balance_before', '0.00')
            ->assertJsonPath('data.treasury_movement.balance_after', '30000.00')
            ->assertJsonPath('meta.idempotent_replay', false);

        $storeA = Store::where('code', 'a')->firstOrFail();
        $storeB = Store::where('code', 'b')->firstOrFail();

        $this->assertSame(2, Piece::forStore($storeA->id)->where('status', PieceStatus::Sold->value)->count());
        $this->assertSame(2, Piece::forStore($storeB->id)->where('status', PieceStatus::Available->value)->count());
        $this->assertSame('30000.00', (string) Treasury::where('store_id', $storeA->id)->firstOrFail()->balance);
        $this->assertSame('0.00', (string) Treasury::where('store_id', $storeB->id)->firstOrFail()->balance);
    }

    public function test_client_cannot_override_store_via_payload(): void
    {
        $storeB = Store::where('code', 'b')->firstOrFail();

        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'spoof-store-test')
            ->postJson('/api/sales', [
                'store_id' => $storeB->id,
                'items' => ['p1', 'p2'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['store_id']);

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_idempotent_replay_with_same_or_reordered_pieces_returns_same_invoice(): void
    {
        $first = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'idem-order-key')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']]);

        $first->assertCreated();
        $invoiceId = $first->json('data.id');
        $invoiceNumber = $first->json('data.invoice_number');

        $second = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'idem-order-key')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']]);

        $second
            ->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $invoiceId)
            ->assertJsonPath('data.invoice_number', $invoiceNumber)
            ->assertJsonPath('meta.idempotent_replay', true);

        // Reordered piece codes must be recognized as the same canonical sale!
        $reordered = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'idem-order-key')
            ->postJson('/api/sales', ['items' => ['p2', 'p1']]);

        $reordered
            ->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $invoiceId)
            ->assertJsonPath('data.invoice_number', $invoiceNumber)
            ->assertJsonPath('meta.idempotent_replay', true);

        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('treasury_movements', 1);
    }

    public function test_same_idempotency_key_with_different_pieces_returns_409_conflict(): void
    {
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'conflict-key-1')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']])
            ->assertCreated();

        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'conflict-key-1')
            ->postJson('/api/sales', ['items' => ['p1']])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');
    }

    public function test_same_idempotency_key_works_independently_in_store_b(): void
    {
        $storeASale = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'cross-store-key')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']]);

        $storeASale
            ->assertCreated()
            ->assertJsonPath('data.invoice_number', 'INV-A-000001')
            ->assertJsonPath('data.store.code', 'a');

        $storeBSale = $this
            ->withHeader('Authorization', 'Bearer token-store-b-cashier')
            ->withHeader('Idempotency-Key', 'cross-store-key')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']]);

        $storeBSale
            ->assertCreated()
            ->assertJsonPath('data.invoice_number', 'INV-B-000001')
            ->assertJsonPath('data.store.code', 'b')
            ->assertJsonPath('data.total', '30000.00');

        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseCount('treasury_movements', 2);
    }

    public function test_each_store_only_sees_its_own_invoices(): void
    {
        $invoiceA = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'iso-a')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']])
            ->assertCreated()
            ->json('data.id');

        $invoiceB = $this
            ->withHeader('Authorization', 'Bearer token-store-b-cashier')
            ->withHeader('Idempotency-Key', 'iso-b')
            ->postJson('/api/sales', ['items' => ['p2']])
            ->assertCreated()
            ->json('data.id');

        $listA = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->getJson('/api/invoices')
            ->assertOk();

        $this->assertCount(1, $listA->json('data'));
        $this->assertSame('INV-A-000001', $listA->json('data.0.invoice_number'));

        $listB = $this
            ->withHeader('Authorization', 'Bearer token-store-b-cashier')
            ->getJson('/api/invoices')
            ->assertOk();

        $this->assertCount(1, $listB->json('data'));
        $this->assertSame('INV-B-000001', $listB->json('data.0.invoice_number'));

        // Cross-store single invoice access is blocked.
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->getJson("/api/invoices/{$invoiceB}")
            ->assertNotFound();

        $this
            ->withHeader('Authorization', 'Bearer token-store-b-cashier')
            ->getJson("/api/invoices/{$invoiceA}")
            ->assertNotFound();
    }

    public function test_if_p2_only_sale_wins_then_bundle_sale_fails_and_p1_stays_available(): void
    {
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'sell-p2-only')
            ->postJson('/api/sales', ['items' => ['p2']])
            ->assertCreated()
            ->assertJsonPath('data.total', '18000.00');

        // Bundle sale requesting [p1, p2] must fail with 409 because p2 is sold, and must NOT sell p1!
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'sell-bundle-after-p2')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'PIECE_ALREADY_SOLD')
            ->assertJsonPath('details.sold_codes.0', 'p2');

        $storeA = Store::where('code', 'a')->firstOrFail();
        $p1 = Piece::forStore($storeA->id)->where('code', 'p1')->firstOrFail();
        $p2 = Piece::forStore($storeA->id)->where('code', 'p2')->firstOrFail();

        $this->assertSame(PieceStatus::Available, $p1->status);
        $this->assertSame(PieceStatus::Sold, $p2->status);
        $this->assertSame('18000.00', (string) Treasury::where('store_id', $storeA->id)->firstOrFail()->balance);

        // p1 is still available and can be sold subsequently.
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'sell-p1-now')
            ->postJson('/api/sales', ['items' => ['p1']])
            ->assertCreated()
            ->assertJsonPath('data.total', '12000.00');
    }

    public function test_treasury_failure_rolls_back_all_writes_and_same_request_succeeds_when_fixed(): void
    {
        // Only a manager can change treasury status.
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->patchJson('/api/treasury/status', ['status' => TreasuryStatus::Frozen->value])
            ->assertForbidden();

        $this
            ->withHeader('Authorization', 'Bearer token-store-a-manager')
            ->patchJson('/api/treasury/status', ['status' => TreasuryStatus::Frozen->value])
            ->assertOk()
            ->assertJsonPath('data.status', 'frozen');

        // Attempt sale while treasury is frozen -> fails after invoice creation attempt and rolls back.
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'recoverable-key')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'TREASURY_UNAVAILABLE');

        $storeA = Store::where('code', 'a')->firstOrFail();
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
        $this->assertDatabaseCount('treasury_movements', 0);
        $this->assertDatabaseCount('idempotency_keys', 0);
        $this->assertSame(0, $storeA->fresh()->last_invoice_seq);
        $this->assertSame(2, Piece::forStore($storeA->id)->where('status', PieceStatus::Available->value)->count());

        // Fix the treasury status and resend the EXACT same request with the EXACT same Idempotency-Key.
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-manager')
            ->patchJson('/api/treasury/status', ['status' => TreasuryStatus::Active->value])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'recoverable-key')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']])
            ->assertCreated()
            ->assertJsonPath('data.invoice_number', 'INV-A-000001')
            ->assertJsonPath('data.total', '30000.00');
    }

    public function test_resending_successful_request_after_app_restart_returns_same_invoice_number(): void
    {
        $initial = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'restart-persist-key')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']]);

        $initial->assertCreated();
        $invoiceNumber = $initial->json('data.invoice_number');

        // Simulate full application boot/restart cycle on a fresh request lifecycle.
        $this->app->forgetScopedInstances();
        $this->app->make('auth')->forgetGuards();

        $replay = $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'restart-persist-key')
            ->postJson('/api/sales', ['items' => ['p2', 'p1']]);

        $replay
            ->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('data.invoice_number', $invoiceNumber)
            ->assertJsonPath('data.total', '30000.00');
    }

    public function test_auth_login_logout_and_validation_edges(): void
    {
        // Unauthenticated
        $this->postJson('/api/sales', ['items' => ['p1']])->assertUnauthorized();

        // Missing Idempotency-Key
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->postJson('/api/sales', ['items' => ['p1']])
            ->assertStatus(400)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_KEY_MISSING');

        // Duplicate piece codes inside one request
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'dup-in-req')
            ->postJson('/api/sales', ['items' => ['p1', 'P1']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.1']);

        // Missing piece code in store
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'missing-piece-req')
            ->postJson('/api/sales', ['items' => ['p1', 'p999']])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'PIECE_NOT_FOUND');

        $storeA = Store::where('code', 'a')->firstOrFail();
        $this->assertSame(PieceStatus::Available, Piece::forStore($storeA->id)->where('code', 'p1')->firstOrFail()->status);

        // Login + me + logout flow
        $login = $this->postJson('/api/auth/login', [
            'email' => 'cashier.a@pos.test',
            'password' => 'password',
            'device_name' => 'pos-terminal-1',
        ])->assertOk();

        $issuedToken = $login->json('data.token');
        $this->assertNotEmpty($issuedToken);

        $this
            ->withHeader('Authorization', "Bearer {$issuedToken}")
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.employee.employee_code', 'EMP-A1')
            ->assertJsonPath('data.employee.store.code', 'a');

        $this
            ->withHeader('Authorization', "Bearer {$issuedToken}")
            ->postJson('/api/auth/logout')
            ->assertOk();

        // Clear cached guard user in same test lifecycle before testing revoked token.
        $this->app->make('auth')->forgetGuards();

        $this
            ->withHeader('Authorization', "Bearer {$issuedToken}")
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_inactive_employee_is_blocked(): void
    {
        $employee = User::where('employee_code', 'EMP-A1')->firstOrFail();
        $employee->update(['is_active' => false]);

        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'inactive-emp')
            ->postJson('/api/sales', ['items' => ['p1']])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'STORE_ACCESS_DENIED');
    }

    public function test_pieces_and_treasury_endpoints_are_scoped_to_employee_store(): void
    {
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->withHeader('Idempotency-Key', 'scoped-read-sale')
            ->postJson('/api/sales', ['items' => ['p1', 'p2']])
            ->assertCreated();

        // Store A sees sold pieces and 30,000 balance + 1 movement.
        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->getJson('/api/pieces?status=sold')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->getJson('/api/pieces/p1')
            ->assertOk()
            ->assertJsonPath('data.status', 'sold');

        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->getJson('/api/treasury')
            ->assertOk()
            ->assertJsonPath('data.balance', '30000.00')
            ->assertJsonCount(1, 'data.movements');

        $this
            ->withHeader('Authorization', 'Bearer token-store-a-cashier')
            ->getJson('/api/treasury/movements')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Store B still sees available pieces and 0.00 balance.
        $this
            ->withHeader('Authorization', 'Bearer token-store-b-cashier')
            ->getJson('/api/pieces?status=available')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this
            ->withHeader('Authorization', 'Bearer token-store-b-cashier')
            ->getJson('/api/treasury')
            ->assertOk()
            ->assertJsonPath('data.balance', '0.00')
            ->assertJsonCount(0, 'data.movements');
    }
}
