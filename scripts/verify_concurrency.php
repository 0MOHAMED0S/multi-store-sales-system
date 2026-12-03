<?php

declare(strict_types=1);

/**
 * End-to-end live verification script against MariaDB and two running HTTP app instances.
 *
 * Usage:
 *   php scripts/verify_concurrency.php
 */

use App\Enums\PieceStatus;
use App\Exceptions\DomainException;
use App\Models\IdempotencyKey;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Piece;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\SaleService;
use Illuminate\Contracts\Console\Kernel;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';

// Worker subprocess mode for true 60-OS-process parallel MariaDB stress testing.
if (($argv[1] ?? null) === '--worker') {
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $rawJson = base64_decode((string) ($argv[2] ?? ''), true);
    $payload = json_decode($rawJson !== false ? $rawJson : '{}', true, 512, JSON_THROW_ON_ERROR);
    $barrierFile = (string) $payload['barrier'];

    while (! file_exists($barrierFile)) {
        usleep(2_000);
    }

    $employee = User::where('employee_code', $payload['employee_code'])->firstOrFail();
    $saleService = $app->make(SaleService::class);

    try {
        $result = $saleService->execute($employee, $payload['items'], $payload['key']);
        echo json_encode([
            'status' => $result->replayed ? 200 : 201,
            'replayed' => $result->replayed,
            'invoice_id' => $result->invoice->id,
            'invoice_number' => $result->invoice->invoice_number,
            'total' => (string) $result->invoice->total,
            'key' => $payload['key'],
        ], JSON_THROW_ON_ERROR);
    } catch (DomainException $e) {
        echo json_encode([
            'status' => $e->getStatusCode(),
            'error_code' => $e->getErrorCode(),
            'key' => $payload['key'],
        ], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        echo json_encode([
            'status' => 500,
            'error' => $e->getMessage(),
            'exception' => $e::class,
            'key' => $payload['key'],
        ], JSON_THROW_ON_ERROR);
    }

    exit(0);
}

// ---------- Main Orchestrator Mode ----------

function assertTrue(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "[FAIL] {$message}\n");
        exit(1);
    }
}

function runArtisan(string $root, string $command): void
{
    $cmd = sprintf('php %s %s', escapeshellarg($root.'/artisan'), $command);
    exec($cmd.' 2>&1', $output, $code);
    if ($code !== 0) {
        fwrite(STDERR, "[FAIL] Artisan '{$command}' exited {$code}:\n".implode("\n", $output)."\n");
        exit(1);
    }
}

/**
 * Start an isolated multi-threaded HTTP instance (Apache+mod_php on Windows XAMPP, or multi-worker php -S).
 *
 * @return array{proc: resource, pipes: array<int, resource>, port: int, cleanup: list<string>, kind: string}
 */
function startServer(string $root, int $port): array
{
    $cleanup = [];
    $xamppApache = 'C:/xampp/apache/bin/httpd.exe';

    if (PHP_OS_FAMILY === 'Windows' && file_exists($xamppApache)) {
        $runId = $port.'_'.str_replace('.', '', uniqid('', true));
        $tmpDir = str_replace('\\', '/', sys_get_temp_dir());
        $docRoot = str_replace('\\', '/', $root.'/public');
        $confFile = "{$tmpDir}/pos_httpd_{$runId}.conf";
        $pidFile = "{$tmpDir}/pos_httpd_{$runId}.pid";
        $errLog = "{$tmpDir}/pos_httpd_{$runId}.log";

        $conf = <<<APACHE
ServerRoot "C:/xampp/apache"
PidFile "{$pidFile}"
ErrorLog "{$errLog}"
LogLevel warn
Listen 127.0.0.1:{$port}
ServerName 127.0.0.1:{$port}

LoadModule authz_core_module modules/mod_authz_core.so
LoadModule dir_module modules/mod_dir.so
LoadModule env_module modules/mod_env.so
LoadModule mime_module modules/mod_mime.so
LoadModule rewrite_module modules/mod_rewrite.so

LoadFile "C:/xampp/php/php8ts.dll"
LoadFile "C:/xampp/php/libpq.dll"
LoadFile "C:/xampp/php/libsqlite3.dll"
LoadModule php_module "C:/xampp/php/php8apache2_4.dll"
PHPINIDir "C:/xampp/php"

<FilesMatch "\\.php\$">
    SetHandler application/x-httpd-php
</FilesMatch>

<IfModule mpm_winnt_module>
    ThreadsPerChild 64
    MaxConnectionsPerChild 0
</IfModule>

DocumentRoot "{$docRoot}"
<Directory "{$docRoot}">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
DirectoryIndex index.php
APACHE;

        file_put_contents($confFile, $conf);
        $cleanup = [$confFile, $pidFile, $errLog];

        $cmd = sprintf('"%s" -f "%s"', $xamppApache, $confFile);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        $kind = 'apache-mpm-winnt';
    } else {
        $cmd = sprintf('PHP_CLI_SERVER_WORKERS=32 php -S 127.0.0.1:%d -t %s', $port, escapeshellarg($root.'/public'));
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        $kind = 'php-cli-workers';
    }

    assertTrue(is_resource($proc), "Failed to start HTTP server on port {$port}.");

    $deadline = microtime(true) + 12.0;
    while (microtime(true) < $deadline) {
        $ch = curl_init("http://127.0.0.1:{$port}/up");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 1,
        ]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200) {
            return ['proc' => $proc, 'pipes' => $pipes, 'port' => $port, 'cleanup' => $cleanup, 'kind' => $kind];
        }
        usleep(100_000);
    }

    $errContent = (isset($errLog) && file_exists($errLog)) ? file_get_contents($errLog) : '';
    fwrite(STDERR, "[FAIL] Server on port {$port} ({$kind}) did not become healthy. Log:\n{$errContent}\n");
    exit(1);
}

/**
 * @param  array{proc: resource, pipes: array<int, resource>, port: int, cleanup: list<string>, kind: string}  $server
 */
function stopServer(array $server): void
{
    $status = proc_get_status($server['proc']);
    if ($status['running'] && PHP_OS_FAMILY === 'Windows') {
        exec("taskkill /F /T /PID {$status['pid']} >NUL 2>&1");
    } else {
        proc_terminate($server['proc']);
    }

    foreach ($server['pipes'] as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    proc_close($server['proc']);

    foreach ($server['cleanup'] as $file) {
        @unlink($file);
    }
}

/**
 * @param  list<string>  $headers
 * @param  array<string, mixed>|null  $body
 * @return array{status: int, headers: array<string, string>, body: array<string, mixed>, raw: string}
 */
function httpRequest(string $method, string $url, array $headers = [], ?array $body = null): array
{
    $ch = curl_init($url);
    $respHeaders = [];

    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_FRESH_CONNECT => true,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json', 'Connection: close'], $headers),
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$respHeaders): int {
            $len = strlen($line);
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return $len;
        },
    ];

    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
    }

    curl_setopt_array($ch, $opts);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    assertTrue($err === '', "cURL error on {$method} {$url}: {$err}");
    $decoded = json_decode($raw, true);

    return [
        'status' => $status,
        'headers' => $respHeaders,
        'body' => is_array($decoded) ? $decoded : [],
        'raw' => $raw,
    ];
}

/**
 * Fire N HTTP POST requests concurrently via curl_multi across multiple server base URLs.
 *
 * @param  list<array{url: string, headers: list<string>, body: array<string, mixed>, key: string}>  $requests
 * @return list<array{status: int, body: array<string, mixed>, key: string, url: string, raw: string, curl_error: string|null}>
 */
function runCurlMulti(array $requests): array
{
    $mh = curl_multi_init();
    $handles = [];
    $handleErrors = [];

    foreach ($requests as $idx => $req) {
        $ch = curl_init($req['url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json', 'Connection: close'], $req['headers']),
            CURLOPT_POSTFIELDS => json_encode($req['body'], JSON_THROW_ON_ERROR),
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$idx] = $ch;
    }

    do {
        $status = curl_multi_exec($mh, $active);
        while ($info = curl_multi_info_read($mh)) {
            if ($info['result'] !== CURLE_OK) {
                $handleErrors[(int) $info['handle']] = curl_strerror($info['result'])." ({$info['result']})";
            }
        }
        if ($active) {
            curl_multi_select($mh, 0.2);
        }
    } while ($active && $status === CURLM_OK);

    while ($info = curl_multi_info_read($mh)) {
        if ($info['result'] !== CURLE_OK) {
            $handleErrors[(int) $info['handle']] = curl_strerror($info['result'])." ({$info['result']})";
        }
    }

    $results = [];
    foreach ($handles as $idx => $ch) {
        $raw = (string) curl_multi_getcontent($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = $handleErrors[(int) $ch] ?? (curl_error($ch) !== '' ? curl_error($ch) : null);

        $decoded = json_decode($raw, true);
        $results[] = [
            'status' => $code,
            'body' => is_array($decoded) ? $decoded : [],
            'key' => $requests[$idx]['key'],
            'url' => $requests[$idx]['url'],
            'raw' => $raw,
            'curl_error' => $curlErr,
        ];

        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }

    curl_multi_close($mh);

    return $results;
}

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$servers = [];
$tempFiles = [];

try {
    echo "=== 1. Resetting & Seeding MariaDB ===\n";
    runArtisan($root, 'migrate:fresh --seed');

    echo "=== 2. Starting Two Multi-Threaded App Instances (ports 8001 & 8002) ===\n";
    $servers[8001] = startServer($root, 8001);
    $servers[8002] = startServer($root, 8002);
    echo "[OK] Both servers healthy ({$servers[8001]['kind']}).\n";

    echo "=== 3. Dual-Instance 60-Request Burst (20 Keys x 3 Requests, Shuffled Order) ===\n";
    $burstRequests = [];
    for ($k = 1; $k <= 20; $k++) {
        $key = sprintf('burst-key-%02d', $k);
        for ($r = 1; $r <= 3; $r++) {
            $port = (($k + $r) % 2 === 0) ? 8001 : 8002;
            $items = ($r === 2) ? ['p2', 'p1'] : ['p1', 'p2'];
            $burstRequests[] = [
                'url' => "http://127.0.0.1:{$port}/api/sales",
                'headers' => [
                    'Authorization: Bearer token-store-a-cashier',
                    "Idempotency-Key: {$key}",
                ],
                'body' => ['items' => $items],
                'key' => $key,
            ];
        }
    }
    shuffle($burstRequests);

    $burstResults = runCurlMulti($burstRequests);
    assertTrue(count($burstResults) === 60, 'Expected 60 HTTP responses.');

    $successes = array_values(array_filter($burstResults, fn (array $r): bool => in_array($r['status'], [200, 201], true)));
    $conflicts = array_values(array_filter($burstResults, fn (array $r): bool => $r['status'] === 409));
    $others = array_values(array_filter($burstResults, fn (array $r): bool => ! in_array($r['status'], [200, 201, 409], true)));

    assertTrue($others === [], 'Unexpected HTTP status codes in burst: '.json_encode($others));
    assertTrue(count($successes) === 3, 'Expected exactly 3 successful responses (winning key x3), got '.count($successes));
    assertTrue(count($conflicts) === 57, 'Expected 57 conflict responses (19 losing keys x3), got '.count($conflicts));

    $winningKeys = array_values(array_unique(array_column($successes, 'key')));
    assertTrue(count($winningKeys) === 1, 'Expected exactly 1 winning idempotency key.');
    $winningKey = $winningKeys[0];

    $winningInvoiceNumbers = array_values(array_unique(array_map(
        fn (array $r): string => (string) ($r['body']['data']['invoice_number'] ?? ''),
        $successes
    )));
    assertTrue(count($winningInvoiceNumbers) === 1 && $winningInvoiceNumbers[0] !== '', 'All 3 winning replays must return the same invoice number.');
    $winningInvoiceNumber = $winningInvoiceNumbers[0];

    $storeA = Store::where('code', 'a')->firstOrFail();

    assertTrue(Invoice::forStore($storeA->id)->count() === 1, 'Store A must have exactly 1 invoice.');
    assertTrue(TreasuryMovement::forStore($storeA->id)->count() === 1, 'Store A must have exactly 1 treasury movement.');
    assertTrue((string) Treasury::where('store_id', $storeA->id)->firstOrFail()->balance === '30000.00', 'Store A balance must be 30000.00.');
    assertTrue((string) TreasuryMovement::forStore($storeA->id)->firstOrFail()->amount === '30000.00', 'Store A movement must be 30000.00.');
    echo "[OK] 60 HTTP burst: winning key={$winningKey}, invoice={$winningInvoiceNumber}, 3x 2xx, 57x 409, balance=30000.00.\n";

    echo "=== 4. Replay Winning Key (Same & Reordered) vs Different Pieces (409) ===\n";
    $replaySame = httpRequest('POST', 'http://127.0.0.1:8002/api/sales', [
        'Authorization: Bearer token-store-a-cashier',
        "Idempotency-Key: {$winningKey}",
    ], ['items' => ['p2', 'p1']]);
    assertTrue($replaySame['status'] === 200, 'Expected 200 on reordered replay.');
    assertTrue(($replaySame['body']['data']['invoice_number'] ?? '') === $winningInvoiceNumber, 'Replay must return exact same invoice number.');

    $diffPieces = httpRequest('POST', 'http://127.0.0.1:8001/api/sales', [
        'Authorization: Bearer token-store-a-cashier',
        "Idempotency-Key: {$winningKey}",
    ], ['items' => ['p1']]);
    assertTrue($diffPieces['status'] === 409, 'Expected 409 when same key is sent with different pieces.');
    assertTrue(($diffPieces['body']['error_code'] ?? '') === 'IDEMPOTENCY_CONFLICT', 'Expected IDEMPOTENCY_CONFLICT.');
    echo "[OK] Same key + reordered pieces = 200 same invoice; different pieces = 409.\n";

    echo "=== 5. Same Key in Store B + Cross-Store Invoice Isolation ===\n";
    $storeBSale = httpRequest('POST', 'http://127.0.0.1:8001/api/sales', [
        'Authorization: Bearer token-store-b-cashier',
        "Idempotency-Key: {$winningKey}",
    ], ['items' => ['p1', 'p2']]);
    assertTrue($storeBSale['status'] === 201, 'Same idempotency key must work independently in Store B.');
    $storeBInvoiceId = $storeBSale['body']['data']['id'];
    $storeBInvoiceNumber = $storeBSale['body']['data']['invoice_number'];

    $listA = httpRequest('GET', 'http://127.0.0.1:8001/api/invoices', ['Authorization: Bearer token-store-a-cashier']);
    $listB = httpRequest('GET', 'http://127.0.0.1:8002/api/invoices', ['Authorization: Bearer token-store-b-cashier']);
    assertTrue(count($listA['body']['data'] ?? []) === 1 && $listA['body']['data'][0]['invoice_number'] === $winningInvoiceNumber, 'Store A must see only its own invoices.');
    assertTrue(count($listB['body']['data'] ?? []) === 1 && $listB['body']['data'][0]['invoice_number'] === $storeBInvoiceNumber, 'Store B must see only its own invoices.');

    $crossView = httpRequest('GET', "http://127.0.0.1:8001/api/invoices/{$storeBInvoiceId}", ['Authorization: Bearer token-store-a-cashier']);
    assertTrue($crossView['status'] === 404, 'Store A must not be able to access Store B invoice.');
    echo "[OK] Same key succeeded in Store B ({$storeBInvoiceNumber}) & store isolation verified.\n";

    echo "=== 6. Full Server Process Stop & Restart Persistence Check ===\n";
    stopServer($servers[8001]);
    stopServer($servers[8002]);
    $servers = [];
    usleep(300_000);

    $servers[8001] = startServer($root, 8001);
    $servers[8002] = startServer($root, 8002);

    $afterRestart = httpRequest('POST', 'http://127.0.0.1:8002/api/sales', [
        'Authorization: Bearer token-store-a-cashier',
        "Idempotency-Key: {$winningKey}",
    ], ['items' => ['p1', 'p2']]);
    assertTrue($afterRestart['status'] === 200, 'Post-restart replay should return 200.');
    assertTrue(($afterRestart['body']['data']['invoice_number'] ?? '') === $winningInvoiceNumber, 'Post-restart replay must return exact same invoice number.');
    echo "[OK] Post-restart replay returned exact invoice number {$winningInvoiceNumber}.\n";

    echo "=== 7. Concurrent [p1, p2] vs [p2] Race Across Dual Instances ===\n";
    $p2WonCount = 0;
    for ($round = 1; $round <= 5; $round++) {
        runArtisan($root, 'migrate:fresh --seed');
        $raceResults = runCurlMulti([
            [
                'url' => 'http://127.0.0.1:8001/api/sales',
                'headers' => ['Authorization: Bearer token-store-a-cashier', "Idempotency-Key: race-bundle-{$round}"],
                'body' => ['items' => ['p1', 'p2']],
                'key' => "race-bundle-{$round}",
            ],
            [
                'url' => 'http://127.0.0.1:8002/api/sales',
                'headers' => ['Authorization: Bearer token-store-a-cashier', "Idempotency-Key: race-p2-{$round}"],
                'body' => ['items' => ['p2']],
                'key' => "race-p2-{$round}",
            ],
        ]);

        $winners = array_values(array_filter($raceResults, fn (array $r): bool => $r['status'] === 201));
        $losers = array_values(array_filter($raceResults, fn (array $r): bool => $r['status'] === 409));
        assertTrue(count($winners) === 1 && count($losers) === 1, "Round {$round}: expected 1 winner (201) and 1 loser (409). Got: ".json_encode($raceResults));

        $storeA = Store::where('code', 'a')->firstOrFail();
        $p1Status = Piece::forStore($storeA->id)->where('code', 'p1')->firstOrFail()->status;
        $p2Status = Piece::forStore($storeA->id)->where('code', 'p2')->firstOrFail()->status;

        if ($winners[0]['key'] === "race-p2-{$round}") {
            $p2WonCount++;
            assertTrue($p1Status === PieceStatus::Available, 'When p2-only wins, p1 MUST stay available!');
            assertTrue($p2Status === PieceStatus::Sold, 'When p2-only wins, p2 must be sold.');
        } else {
            assertTrue($p1Status === PieceStatus::Sold && $p2Status === PieceStatus::Sold, 'When bundle wins, both pieces must be sold.');
        }
    }
    echo "[OK] 5 concurrent [p1, p2] vs [p2] races passed cleanly (p2-only won {$p2WonCount}/5 times, p1 preserved whenever p2 won).\n";

    echo "=== 8. Treasury Failure Rollback -> Fix -> Retry Same Key Succeeds ===\n";
    runArtisan($root, 'migrate:fresh --seed');
    $freeze = httpRequest('PATCH', 'http://127.0.0.1:8001/api/treasury/status', [
        'Authorization: Bearer token-store-a-manager',
    ], ['status' => 'frozen']);
    assertTrue($freeze['status'] === 200, 'Manager should freeze Store A treasury.');

    $failedSale = httpRequest('POST', 'http://127.0.0.1:8002/api/sales', [
        'Authorization: Bearer token-store-a-cashier',
        'Idempotency-Key: rollback-then-recover',
    ], ['items' => ['p1', 'p2']]);
    assertTrue($failedSale['status'] === 422, 'Frozen treasury must fail sale with 422.');

    $storeA = Store::where('code', 'a')->firstOrFail();
    assertTrue(Invoice::count() === 0, 'Invoices must roll back to 0.');
    assertTrue(InvoiceItem::count() === 0, 'Invoice items must roll back to 0.');
    assertTrue(TreasuryMovement::count() === 0, 'Treasury movements must roll back to 0.');
    assertTrue(IdempotencyKey::count() === 0, 'Idempotency keys must roll back to 0.');
    assertTrue(Piece::forStore($storeA->id)->where('status', PieceStatus::Available->value)->count() === 2, 'Both pieces must stay available.');

    $unfreeze = httpRequest('PATCH', 'http://127.0.0.1:8001/api/treasury/status', [
        'Authorization: Bearer token-store-a-manager',
    ], ['status' => 'active']);
    assertTrue($unfreeze['status'] === 200, 'Manager should reactivate Store A treasury.');

    $recoveredSale = httpRequest('POST', 'http://127.0.0.1:8001/api/sales', [
        'Authorization: Bearer token-store-a-cashier',
        'Idempotency-Key: rollback-then-recover',
    ], ['items' => ['p1', 'p2']]);
    assertTrue($recoveredSale['status'] === 201, 'Retry with same key after treasury fix must succeed.');
    assertTrue(($recoveredSale['body']['data']['total'] ?? '') === '30000.00', 'Recovered invoice total must be 30000.00.');
    echo "[OK] Treasury failure rolled back cleanly, and retry with same key succeeded (30000.00).\n";

    echo "=== 9. True 60-OS-Process Parallel Burst Against MariaDB ===\n";
    runArtisan($root, 'migrate:fresh --seed');
    $barrierFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pos_barrier_'.uniqid('', true);
    $tempFiles[] = $barrierFile;

    $workers = [];
    for ($k = 1; $k <= 20; $k++) {
        $key = sprintf('os-burst-%02d', $k);
        for ($r = 1; $r <= 3; $r++) {
            $payload = json_encode([
                'barrier' => $barrierFile,
                'employee_code' => 'EMP-A1',
                'items' => ($r === 2) ? ['p2', 'p1'] : ['p1', 'p2'],
                'key' => $key,
            ], JSON_THROW_ON_ERROR);

            $cmd = sprintf(
                'php %s --worker %s',
                escapeshellarg(__FILE__),
                base64_encode($payload)
            );
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            assertTrue(is_resource($proc), 'Failed to spawn parallel worker.');
            $workers[] = ['proc' => $proc, 'pipes' => $pipes];
        }
    }

    file_put_contents($barrierFile, 'go');

    $osResults = [];
    foreach ($workers as $w) {
        $stdout = stream_get_contents($w['pipes'][1]);
        $stderr = stream_get_contents($w['pipes'][2]);
        fclose($w['pipes'][1]);
        fclose($w['pipes'][2]);
        $exitCode = proc_close($w['proc']);
        assertTrue($exitCode === 0, "Worker exited {$exitCode}: {$stderr}");
        $osResults[] = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
    }

    $osSuccess = array_values(array_filter($osResults, fn (array $r): bool => in_array($r['status'], [200, 201], true)));
    $osConflict = array_values(array_filter($osResults, fn (array $r): bool => $r['status'] === 409));
    $osErrors = array_values(array_filter($osResults, fn (array $r): bool => ! in_array($r['status'], [200, 201, 409], true)));

    assertTrue($osErrors === [], 'Unexpected errors in 60-OS-process burst: '.json_encode($osErrors));
    assertTrue(count($osSuccess) === 3, 'Expected 3 successful replays in 60-OS-process burst, got '.count($osSuccess));
    assertTrue(count($osConflict) === 57, 'Expected 57 conflicts in 60-OS-process burst, got '.count($osConflict));

    $osWinKeys = array_values(array_unique(array_column($osSuccess, 'key')));
    $osWinInvs = array_values(array_unique(array_column($osSuccess, 'invoice_number')));
    assertTrue(count($osWinKeys) === 1 && count($osWinInvs) === 1, 'All 3 winning OS workers must agree on key and invoice number.');

    $storeA = Store::where('code', 'a')->firstOrFail();
    assertTrue(Invoice::forStore($storeA->id)->count() === 1, 'Store A must have exactly 1 invoice after 60-OS-process burst.');
    assertTrue(TreasuryMovement::forStore($storeA->id)->count() === 1, 'Store A must have exactly 1 movement after 60-OS-process burst.');
    assertTrue((string) Treasury::where('store_id', $storeA->id)->firstOrFail()->balance === '30000.00', 'Store A balance must be 30000.00.');
    echo "[OK] 60-OS-process MariaDB burst passed: key={$osWinKeys[0]}, invoice={$osWinInvs[0]}, 0 errors/deadlocks.\n";

    runArtisan($root, 'migrate:fresh --seed');
    echo "\nALL DUAL-INSTANCE & MARIADB CONCURRENCY CHECKS PASSED! Database reset & freshly seeded.\n";
} finally {
    foreach ($servers as $srv) {
        stopServer($srv);
    }
    foreach ($tempFiles as $f) {
        @unlink($f);
    }
}
