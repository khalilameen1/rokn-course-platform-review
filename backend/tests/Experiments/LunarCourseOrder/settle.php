<?php

declare(strict_types=1);
use App\Models\Order;
use App\Services\KashierCallbackSignatureService;
use App\Services\KashierOrderSettlementService;
use App\Services\KashierProviderOrderService;
use App\Services\KashierService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function awaitMarker(string $path): void
{
    $end = microtime(true) + 12;
    while (! is_file($path)) {
        if (microtime(true) > $end) {
            throw new RuntimeException('peer did not reach lock');
        }
        usleep(5000);
        clearstatcache(true, $path);
    }
}
function settleTrial(string $source, string $raw, array $params, array $headers, string $dir): array
{
    if (! app(KashierCallbackSignatureService::class)->validate($headers, $raw, app(KashierService::class), $params)) {
        return ['outcome' => 'invalid_signature'];
    }
    $ref = $params['merchantOrderId'] ?? '';
    $issued = Order::where('order_ref', $ref)->firstOrFail();
    Http::fake(['https://test-api.kashier.io/payments/orders/'.$ref => Http::response(json_decode(file_get_contents($dir.'/provider.json'), true, flags: JSON_THROW_ON_ERROR))]);
    $verified = app(KashierProviderOrderService::class)->captureEvidence($ref, null, []);
    if (! $verified) {
        return ['outcome' => 'unconfirmed'];
    }
    [$tx,$envelope] = $verified;
    $first = trim(file_get_contents($dir.'/first'));
    if ($first !== '' && $first !== $source) {
        awaitMarker($dir.'/locked');
        touch($dir.'/contending');
    }
    $connection = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    $wait = 0;
    $observed = false;
    DB::listen(function ($query) use (&$wait, &$observed, $first, $source, $dir) {
        if ($observed || ! str_contains($query->sql, '`users`') || ! str_contains(strtolower($query->sql), 'for update')) {
            return;
        }
        $observed = true;
        $wait = (int) $query->time;
        if ($first === $source) {
            touch($dir.'/locked');
            awaitMarker($dir.'/contending');
            usleep(250000);
        }
    });
    try {
        $settled = app(KashierOrderSettlementService::class)->fulfillOrder($issued, $tx, $envelope);
    } catch (RuntimeException $error) {
        if (! str_contains($error->getMessage(), 'mismatch')) {
            throw $error;
        }

        return ['outcome' => 'terms_mismatch'];
    }
    checkTrial($observed && $settled->isFinanciallyEffective(), 'Provider capture was not settled under lock');

    return ['source' => $source, 'connection' => $connection, 'wait_ms' => $wait, 'outcome' => 'settled'];
}
