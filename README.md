# Multi-Store Atomic POS Sales API

> A production-grade **Laravel 12 + MariaDB (InnoDB)** REST API implementing atomic multi-store piece sales, strict tenant isolation, database-backed cross-instance idempotency, deadlock-free pessimistic locking, and full transactional rollback/recovery.

---

## Table of Contents

- [Documentation & Visual Diagrams](#documentation--visual-diagrams)
- [Core Business & Concurrency Guarantees](#core-business--concurrency-guarantees)
- [Project Structure](#project-structure)
- [Database Schema & Constraints](#database-schema--constraints)
- [Setup & Seeded Fixtures](#setup--seeded-fixtures)
- [API Reference & cURL Playbook](#api-reference--curl-playbook)
- [Error Codes & Domain Exceptions](#error-codes--domain-exceptions)
- [Testing & 60-Request Concurrency Verification](#testing--60-request-concurrency-verification)

---

## Documentation & Visual Diagrams

All architectural diagrams, database schemas, and developer API docs are stored in [`docs/`](docs/):

| Artifact | Purpose |
| --- | --- |
| [`docs/POS_Sales_Architecture_ERD_Mapping.pdf`](docs/POS_Sales_Architecture_ERD_Mapping.pdf) | 5-page architecture report: API route mapping, Crow's-foot ERD, transaction lock ordering, data dictionary, and verified test matrix |
| [`docs/POS_API_Documentation.pdf`](docs/POS_API_Documentation.pdf) | 6-page REST API reference: headers, seeded tokens, full JSON request/response examples, error payloads, and cURL playbook |
| [`docs/POS_ERD_and_Database_Schema.pdf`](docs/POS_ERD_and_Database_Schema.pdf) | 6-page database reference: vector ERD, all 15 foreign key relationships, column-by-column table specs, migrations, and enums |
| [`docs/erd-diagram.svg`](docs/erd-diagram.svg) | Standalone vector Crow's-foot Entity-Relationship Diagram |
| [`docs/system-mapping.svg`](docs/system-mapping.svg) | Standalone vector transaction pipeline, lock hierarchy, and dual-instance idempotency flow |

### Entity-Relationship Diagram

![Entity-Relationship Diagram](docs/erd-diagram.svg)

### Atomic Transaction & Lock Ordering Flow

![Atomic Transaction and Lock Ordering Mapping](docs/system-mapping.svg)

---

## Core Business & Concurrency Guarantees

1. **Strict Store Scoping from Employee Account**:
   - Stores (`a` and `b`) are resolved exclusively from the authenticated employee (`users.store_id`) via [`EnsureActiveStoreEmployee`](app/Http/Middleware/EnsureActiveStoreEmployee.php) and [`SaleService::resolveActiveStore()`](app/Services/SaleService.php).
   - Client-supplied `store_id` or `store_code` fields in `POST /api/sales` are explicitly prohibited (`422`) by [`StoreSaleRequest`](app/Http/Requests/StoreSaleRequest.php).
   - Every query for invoices, pieces, and treasury movements is scoped with `scopeForStore($user->store_id)`. Store `a` cannot view Store `b`'s invoices (`404 INVOICE_NOT_FOUND`).

2. **Shared Piece Codes Across Stores**:
   - Store `a` and Store `b` each own independent inventory rows for `p1` (`12000.00` EGP) and `p2` (`18000.00` EGP), enforced by `UNIQUE(store_id, code)` on `pieces`.
   - Selling `p1` and `p2` in Store `a` transitions only Store `a`'s pieces to `sold` (`sold_at` recorded), leaving Store `b`'s pieces `available`.

3. **Single ACID Transaction Across All Entities**:
   - Inside one `DB::transaction()` in [`SaleService`](app/Services/SaleService.php), the API atomically:
     1. Claims `(store_id, idempotency_key)` in `idempotency_keys`.
     2. Locks requested `pieces` in deterministic ascending ID order (`ORDER BY id FOR UPDATE`).
     3. Validates piece existence and `available` status.
     4. Locks the `stores` row (`FOR UPDATE`) and increments `last_invoice_seq` to format gap-free per-store invoice numbers (`INV-A-000001`, `INV-B-000001`).
     5. Writes `invoices` (`subtotal` and `total` calculated with `bcadd(..., 2)`), `invoice_items`, and updates `pieces.status = 'sold'`.
     6. Delegates to [`TreasuryService::recordSaleMovement()`](app/Services/TreasuryService.php) to lock `treasuries` (`FOR UPDATE`), verify `active` status, increment `balance`, and append an immutable `treasury_movements` ledger row.
     7. Saves `invoice_id`, `response_status`, and `response_body` on the `idempotency_keys` record.

4. **Complete Rollback & Retry After Treasury Failure**:
   - If [`TreasuryService`](app/Services/TreasuryService.php) throws [`TreasuryUnavailableException`](app/Exceptions/TreasuryUnavailableException.php) (e.g., `treasuries.status === 'frozen'`) or any runtime/DB exception **after** `invoices`, `invoice_items`, and `pieces` were already written inside the open transaction, Laravel rolls back every SQL write, **including the `idempotency_keys` claim and `last_invoice_seq` increment**.
   - Once the treasury issue is resolved (`active`), resending the exact same request with the **exact same `Idempotency-Key`** succeeds (`201 Created`).

5. **Order-Independent, Store-Scoped & Restart-Persistent Idempotency**:
   - Piece codes are trimmed, lowercased, and sorted (`["p2", "p1"]` canonicalizes identically to `["p1", "p2"]`) before computing the SHA-256 `request_hash`.
   - Replaying the same `Idempotency-Key` with the same canonical piece set returns HTTP `200 OK` (`Idempotency-Replayed: true`) with the identical invoice and `invoice_number` across concurrent instances and full server restarts.
   - Reusing the same `Idempotency-Key` in the same store with different pieces returns `409 Conflict` (`IDEMPOTENCY_CONFLICT`).
   - Because uniqueness is `UNIQUE(store_id, idempotency_key)`, the same key works independently in Store `b`.

6. **Deadlock-Free Concurrency Control**:
   - **INSERT-first idempotency claim**: Avoids the classic InnoDB `SELECT ... FOR UPDATE` gap-lock deadlock on non-existent rows. Concurrent requests with the same key block at the unique index insert; once the leader commits, followers catch `UniqueConstraintViolationException`, roll back their empty transaction, and replay (or return `409` on payload mismatch).
   - **Global lock order**: `idempotency_keys` -> `pieces (ORDER BY id ASC)` -> `stores` -> `treasuries`, eliminating lock-inversion cycles (e.g. `["p2", "p1"]` vs `["p1", "p2"]` or `["p1", "p2"]` vs `["p2"]`).
   - **Transient lock retry**: `SaleService::runWithDeadlockRetry()` retries up to `8` times with jittered backoff on SQLSTATE `40001` and MySQL/MariaDB codes `1213` / `1205`.
   - **Stateless auth without contention**: [`BearerTokenGuard`](app/Auth/BearerTokenGuard.php) authenticates via SHA-256 hashed rows in `api_tokens` and throttles `last_used_at` updates to once every 5 minutes to avoid row-lock contention under request bursts.

---

## Project Structure

```text
app/
|-- Auth/
|   `-- BearerTokenGuard.php                  # Stateless SHA-256 Bearer guard with throttled last_used_at
|-- Console/Commands/
|   `-- SetTreasuryStatusCommand.php          # CLI: php artisan pos:treasury {storeCode} {active|frozen}
|-- DTOs/
|   `-- SaleResult.php                        # Readonly result DTO (Invoice + replayed flag)
|-- Enums/
|   |-- EmployeeRole.php                      # cashier | manager
|   |-- InvoiceStatus.php                     # paid
|   |-- PieceStatus.php                       # available | sold
|   |-- TreasuryMovementDirection.php         # in | out
|   |-- TreasuryMovementType.php              # sale
|   `-- TreasuryStatus.php                    # active | frozen
|-- Exceptions/
|   |-- DomainException.php                   # JSON-rendering base domain exception
|   |-- IdempotencyConflictException.php      # 409 IDEMPOTENCY_CONFLICT
|   |-- IdempotencyRaceException.php          # Internal concurrent-insert signal for clean rollback
|   |-- PieceAlreadySoldException.php         # 409 PIECE_ALREADY_SOLD
|   |-- PieceNotFoundException.php            # 422 PIECE_NOT_FOUND
|   |-- StoreAccessException.php              # 403 STORE_ACCESS_DENIED
|   `-- TreasuryUnavailableException.php      # 422 TREASURY_UNAVAILABLE
|-- Http/
|   |-- Controllers/Api/
|   |   |-- AuthController.php                # login, me, logout
|   |   |-- InvoiceController.php             # store-scoped index & show
|   |   |-- PieceController.php               # store-scoped index & show
|   |   |-- SaleController.php                # atomic idempotent POST /api/sales
|   |   `-- TreasuryController.php            # show, movements, manager-only updateStatus
|   |-- Middleware/
|   |   |-- EnsureActiveStoreEmployee.php     # Validates active employee + active assigned store
|   |   `-- RequireIdempotencyKey.php         # Enforces Idempotency-Key header (<= 128 chars)
|   |-- Requests/
|   |   |-- LoginRequest.php
|   |   |-- StoreSaleRequest.php              # Prohibits store_id/store_code; validates distinct items[]
|   |   `-- UpdateTreasuryStatusRequest.php   # Restricts treasury status updates to manager role
|   `-- Resources/                            # Employee, Invoice, InvoiceItem, Piece, Store, Treasury, Movement
|-- Models/                                   # Store, User, ApiToken, Piece, Invoice, InvoiceItem, Treasury, TreasuryMovement, IdempotencyKey
|-- Providers/AppServiceProvider.php          # Registers 'api_token' guard + container request refresh hook
`-- Services/
    |-- SaleService.php                       # Core atomic sale, idempotency & locking engine
    `-- TreasuryService.php                   # Locked balance update & immutable movement writer
database/
|-- factories/                                # StoreFactory, UserFactory, PieceFactory, TreasuryFactory
|-- migrations/                               # 0001_01_01_* + 2026_12_02_000001..000009
`-- seeders/                                  # DatabaseSeeder, StoreSeeder, PieceSeeder, EmployeeSeeder
docs/                                         # PDFs & standalone vector SVGs
routes/api.php                                # 11 REST API routes
scripts/verify_concurrency.php                # Live dual-Apache + MariaDB + 60-OS-process concurrency harness
tests/
|-- Unit/SaleServiceUnitTest.php
`-- Feature/SaleApiTest.php
```

---

## Database Schema & Constraints

| Table | Purpose | Key Constraints & Indexes |
| --- | --- | --- |
| `stores` | Store tenants (`a`, `b`) & invoice sequence | `PK(id)`, `UQ(code)` |
| `users` | Employees (`store_id`, `employee_code`, `role`, `is_active`) | `PK(id)`, `FK(store_id) RESTRICT`, `UQ(email)`, `UQ(employee_code)` |
| `api_tokens` | SHA-256 Bearer tokens for multi-instance auth | `PK(id)`, `FK(user_id) CASCADE`, `UQ(token)`, `IDX(user_id, expires_at)` |
| `pieces` | Per-store serialized inventory items | `PK(id)`, `FK(store_id) CASCADE`, `UQ(store_id, code)`, `IDX(store_id, status)` |
| `invoices` | Store-scoped sales headers | `PK(id)`, `FK(store_id) RESTRICT`, `FK(employee_id) RESTRICT`, `UQ(store_id, invoice_number)`, `IDX(store_id, issued_at)` |
| `invoice_items` | Sold piece snapshots per invoice | `PK(id)`, `FK(invoice_id) CASCADE`, `FK(store_id) RESTRICT`, `FK(piece_id) RESTRICT`, `UQ(piece_id)`, `UQ(invoice_id, piece_id)` |
| `treasuries` | 1:1 cashbox per store (`active` \| `frozen`) | `PK(id)`, `FK(store_id) CASCADE`, `UQ(store_id)` |
| `treasury_movements` | Immutable cashbox ledger | `PK(id)`, `FK(treasury_id, store_id, invoice_id, employee_id) RESTRICT`, `UQ(invoice_id, type)`, `IDX(store_id, recorded_at)` |
| `idempotency_keys` | Persistent replay & payload-hash store | `PK(id)`, `FK(store_id, invoice_id) CASCADE`, `UQ(store_id, idempotency_key)` |

---

## Setup & Seeded Fixtures

### Requirements

- PHP `^8.2` with `pdo_mysql`, `pdo_sqlite`, `bcmath`, `curl`, `mbstring`, `openssl`
- MariaDB `10.4+` or MySQL `8.0+` (InnoDB)
- Composer

### Installation & Database Migration

1. Configure `.env` (defaults already target local MariaDB/MySQL):

   ```dotenv
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=task1
   DB_USERNAME=root
   DB_PASSWORD=
   ```

2. Install dependencies & ensure database `task1` exists:

   ```bash
   composer install
   php artisan key:generate
   ```

3. Run all migrations and seeders (all seeders are idempotent):

   ```bash
   php artisan migrate:fresh --seed
   ```

### Seeded Data Summary

- **Stores & Treasuries** ([`StoreSeeder`](database/seeders/StoreSeeder.php)):
  - `a` (`Store A`) - `Main Cashbox - Store A`, balance `0.00` EGP, status `active`
  - `b` (`Store B`) - `Main Cashbox - Store B`, balance `0.00` EGP, status `active`
- **Pieces** ([`PieceSeeder`](database/seeders/PieceSeeder.php)):
  - Both Store `a` and Store `b` receive `p1` (`12000.00` EGP, `available`) and `p2` (`18000.00` EGP, `available`).
- **Employees & Local/Testing Dev Tokens** ([`EmployeeSeeder`](database/seeders/EmployeeSeeder.php), password for all accounts: `password`):

| Store | Employee Code | Email | Role | Local/Test Bearer Token |
| --- | --- | --- | --- | --- |
| `a` | `EMP-A1` | `cashier.a@pos.test` | `cashier` | `token-store-a-cashier` |
| `a` | `EMP-A2` | `manager.a@pos.test` | `manager` | `token-store-a-manager` |
| `b` | `EMP-B1` | `cashier.b@pos.test` | `cashier` | `token-store-b-cashier` |
| `b` | `EMP-B2` | `manager.b@pos.test` | `manager` | `token-store-b-manager` |

---

## API Reference & cURL Playbook

### Endpoints

| Method | Endpoint | Auth / Middleware | Description |
| --- | --- | --- | --- |
| `POST` | `/api/auth/login` | Public | Authenticates employee (`email`, `password`, optional `device_name`) and returns a Bearer token |
| `GET` | `/api/auth/me` | `auth:api`, `store.employee` | Returns authenticated employee & assigned store |
| `POST` | `/api/auth/logout` | `auth:api`, `store.employee` | Revokes the current Bearer token |
| `POST` | `/api/sales` | `auth:api`, `store.employee`, `idempotency` | Executes atomic sale in employee's store (`201` created, `200` replay, `409` conflict) |
| `GET` | `/api/invoices` | `auth:api`, `store.employee` | Lists paginated invoices for employee's store (`?per_page=15`, max `100`) |
| `GET` | `/api/invoices/{invoice}` | `auth:api`, `store.employee` | Gets single invoice by `id` or `invoice_number` within store (`404` for other stores) |
| `GET` | `/api/pieces` | `auth:api`, `store.employee` | Lists store pieces (optional `?status=available\|sold`) |
| `GET` | `/api/pieces/{code}` | `auth:api`, `store.employee` | Gets store piece by code (`p1`, `p2`) |
| `GET` | `/api/treasury` | `auth:api`, `store.employee` | Gets store treasury balance, status & latest 20 movements |
| `GET` | `/api/treasury/movements` | `auth:api`, `store.employee` | Lists paginated treasury movements for employee's store |
| `PATCH` | `/api/treasury/status` | `auth:api`, `store.employee` (Manager) | Updates store treasury status (`active` \| `frozen`) |

### cURL Examples

**1. Execute Sale in Store A (`p1` + `p2` = `30000.00` EGP):**

```bash
curl -X POST http://127.0.0.1:8000/api/sales \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer token-store-a-cashier" \
  -H "Idempotency-Key: sale-001" \
  -d '{"items": ["p1", "p2"]}'
```

**2. Replay Same Key with Reordered Pieces (returns `200 OK` & identical `invoice_number`):**

```bash
curl -X POST http://127.0.0.1:8000/api/sales \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer token-store-a-cashier" \
  -H "Idempotency-Key: sale-001" \
  -d '{"items": ["p2", "p1"]}'
```

**3. Reuse Same Key with Different Pieces (returns `409 IDEMPOTENCY_CONFLICT`):**

```bash
curl -X POST http://127.0.0.1:8000/api/sales \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer token-store-a-cashier" \
  -H "Idempotency-Key: sale-001" \
  -d '{"items": ["p1"]}'
```

**4. Reuse Same Key Independently in Store B (returns `201 Created`, `INV-B-000001`):**

```bash
curl -X POST http://127.0.0.1:8000/api/sales \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer token-store-b-cashier" \
  -H "Idempotency-Key: sale-001" \
  -d '{"items": ["p1", "p2"]}'
```

**5. Simulate Treasury Failure, Verify Rollback, Recover & Retry Same Key:**

```bash
# Freeze Store A treasury (via manager API or Artisan CLI)
php artisan pos:treasury a frozen

# Fails with 422 TREASURY_UNAVAILABLE; invoice, items, pieces & idempotency key roll back
curl -X POST http://127.0.0.1:8000/api/sales \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer token-store-a-cashier" \
  -H "Idempotency-Key: retry-after-fix" \
  -d '{"items": ["p1", "p2"]}'

# Reactivate treasury & resend the exact same request -> 201 Created!
php artisan pos:treasury a active
```

---

## Error Codes & Domain Exceptions

| HTTP | `error_code` | Trigger Condition |
| --- | --- | --- |
| `400` | `IDEMPOTENCY_KEY_MISSING` | Missing or blank `Idempotency-Key` header on `POST /api/sales` |
| `401` | `INVALID_CREDENTIALS` / Unauthenticated | Invalid login credentials or missing/expired/revoked Bearer token |
| `403` | `STORE_ACCESS_DENIED` / Forbidden | Inactive employee/store, unassigned store, or cashier calling manager endpoint |
| `404` | `INVOICE_NOT_FOUND` / `PIECE_NOT_FOUND` | Record missing in employee's store (including cross-store IDs) |
| `409` | `IDEMPOTENCY_CONFLICT` | Same `Idempotency-Key` already committed in same store with different canonical pieces |
| `409` | `PIECE_ALREADY_SOLD` | One or more requested pieces have `status != available`; transaction rolled back |
| `422` | `PIECE_NOT_FOUND` / Validation | Unknown piece code, `Idempotency-Key > 128` chars, duplicate piece in payload, or prohibited `store_id` |
| `422` | `TREASURY_UNAVAILABLE` | Store treasury missing or `frozen`; all writes rolled back atomically |

---

## Testing & 60-Request Concurrency Verification

### 1. Code Formatting (Laravel Pint)

```bash
php vendor/bin/pint --test
```

### 2. PHPUnit Unit & Feature Suite (`16 tests, 145 assertions`)

```bash
php artisan test
```

- **[`SaleServiceUnitTest`](tests/Unit/SaleServiceUnitTest.php)**: Verifies piece-code canonicalization/hashing and simulates a `RuntimeException` inside `TreasuryService::recordSaleMovement()` **after** `Invoice`, `InvoiceItem`, and `sold` `Piece` updates have already executed inside the DB transaction, proving 100% rollback and successful same-key retry.
- **[`SaleApiTest`](tests/Feature/SaleApiTest.php)**: Covers single-transaction sales, store-spoofing rejection, reordered idempotent replays, `409` payload conflicts, Store `b` same-key reuse, strict invoice/piece/treasury isolation, `["p2"]` vs `["p1", "p2"]` keeping `p1` available, frozen-treasury rollback & recovery, post-restart replay (`forgetScopedInstances` + `forgetGuards`), login/logout, and validation edges.

### 3. Live Dual-Instance & MariaDB 60-Request Concurrency Harness

```bash
php scripts/verify_concurrency.php
```

This end-to-end script executes directly against MariaDB (`task1`) and two separate multi-threaded HTTP instances (`apache-mpm-winnt` with `ThreadsPerChild 64` on ports `8001` & `8002` on Windows, or `PHP_CLI_SERVER_WORKERS=32` on Unix):

1. **Dual-Instance 60-Request HTTP Burst**: Fires 60 simultaneous `curl_multi` requests (20 distinct keys x 3 requests each, distributed across ports `8001` & `8002` with shuffled `["p2", "p1"]` ordering). Verifies **1 invoice** (`INV-A-000001`), **1 treasury movement** (`30000.00`), balance `30000.00`, `3 x 2xx` replays for the winning key, and `57 x 409` responses.
2. **Replay vs Payload Conflict**: Replays winning key with `["p2", "p1"]` (`200`) and tests `["p1"]` (`409 IDEMPOTENCY_CONFLICT`).
3. **Cross-Store Key Reuse & Invoice Isolation**: Executes the same winning key in Store `b` (`201`, `INV-B-000001`) and confirms `GET /api/invoices` & `GET /api/invoices/{id}` isolate stores (`404` across stores).
4. **Full Server Stop & Restart Persistence**: Terminates both server processes, boots fresh instances on `8001` & `8002`, resends the winning key, and verifies `200 OK` with the identical `invoice_number`.
5. **Concurrent `["p1", "p2"]` vs `["p2"]` Races**: Runs 5 concurrent rounds across both instances and verifies `p1` remains `available` whenever `["p2"]` wins.
6. **Treasury Failure Rollback & Same-Key Recovery**: Freezes Store `a` treasury (`422`), verifies 0 invoices/items/movements/idempotency rows remain, reactivates treasury, and verifies retrying the exact same key succeeds (`30000.00`).
7. **60-OS-Process Parallel Burst**: Spawns 60 simultaneous PHP worker processes synchronized on a barrier file hitting MariaDB concurrently (20 keys x 3), verifying 1 invoice, 1 treasury movement (`30000.00`), `3 x 2xx`, `57 x 409`, and `0` errors/deadlocks, then resets the DB cleanly via `php artisan migrate:fresh --seed`.
