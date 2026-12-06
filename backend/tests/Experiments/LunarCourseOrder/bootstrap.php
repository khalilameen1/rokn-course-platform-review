<?php

declare(strict_types=1);

use App\Services\CourseCashOrder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

chdir(dirname(__DIR__, 3));
require_once 'vendor/autoload.php';
if ($fixture = getenv('ROKN_TRIAL_ENV')) {
    Dotenv\Dotenv::createMutable(dirname($fixture), basename($fixture))->load();
}
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$target = getenv('ROKN_TRIAL_DATABASE');
if (! $target || ! preg_match('/^lunar_order_trial_\d+$/D', $target) || config('database.default') !== 'mysql' ||
    config('database.connections.mysql.host') !== '127.0.0.1' || config('database.connections.mysql.url')) {
    throw new LogicException('A dedicated loopback MySQL trial database is required');
}
config(['database.connections.mysql.database' => $target]);
DB::purge('mysql');
if (DB::selectOne('SELECT DATABASE() AS db')->db !== $target) {
    throw new LogicException('Unexpected database');
}
Http::preventStrayRequests();
config(['kashier.mode' => 'test', 'kashier.test' => [
    'base_url' => 'https://test-iframe.kashier.io', 'mid' => 'MID-LAB',
    'api_key' => 'only-for-local-fixtures', 'secret_key' => 'test-fixture',
]]);
require_once __DIR__.'/CourseOrderTrial.php';
$app->instance(CourseCashOrder::class, new CourseOrderTrial($app->make(CourseCashOrder::class)));
function checkTrial(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}
