<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CourseCashPriceMigrationTest extends TestCase
{
    public static function interruptedColumns(): array
    {
        return [
            'fresh' => [false, false, false],
            'price only' => [true, false, false],
            'coin rate already set' => [true, true, false],
            'discount already set' => [true, false, true],
            'schema committed before migration was recorded' => [true, true, true],
        ];
    }

    #[DataProvider('interruptedColumns')]
    public function test_migrate_completes_once_and_preserves_existing_values(bool $price, bool $rate, bool $discount): void
    {
        $source = DB::getDefaultConnection();
        $connection = 'cash_price_test';
        $config = config('database.connections.'.$source);
        $config['prefix'] = 'price_'.bin2hex(random_bytes(5)).'_';
        config(['database.connections.'.$connection => $config]);
        DB::setDefaultConnection($connection);

        try {
            Schema::create('course_access_plans', function (Blueprint $table) use ($price) {
                $table->id();
                if ($price) {
                    $table->decimal('price_egp', 10, 2)->nullable();
                }
            });
            Schema::create('settings', function (Blueprint $table) use ($rate, $discount) {
                $table->id();
                if ($rate) {
                    $table->unsignedInteger('reward_coin_piastres')->default(0);
                }
                if ($discount) {
                    $table->unsignedTinyInteger('reward_discount_percent')->default(0);
                }
            });

            DB::table('course_access_plans')->insert(['id' => 1] + ($price ? ['price_egp' => '19.75'] : []));
            DB::table('settings')->insert(['id' => 1]
                + ($rate ? ['reward_coin_piastres' => 12] : [])
                + ($discount ? ['reward_discount_percent' => 25] : []));

            $name = '2026_12_06_000002_add_course_cash_prices';
            $options = ['--database' => $connection, '--path' => ['database/migrations/'.$name.'.php'], '--force' => true];
            for ($attempt = 0; $attempt < 2; $attempt++) {
                self::assertSame(0, Artisan::call('migrate', $options), Artisan::output());
                $storedPrice = DB::table('course_access_plans')->where('id', 1)->value('price_egp');
                self::assertSame($price ? '19.75' : null, $storedPrice === null ? null : (string) $storedPrice);
                $settings = DB::table('settings')->where('id', 1)->firstOrFail();
                self::assertSame($rate ? 12 : 0, (int) $settings->reward_coin_piastres);
                self::assertSame($discount ? 25 : 0, (int) $settings->reward_discount_percent);
                self::assertSame(1, DB::table('migrations')->where('migration', $name)->count());
            }
        } finally {
            Schema::dropIfExists('settings');
            Schema::dropIfExists('course_access_plans');
            Schema::dropIfExists('migrations');
            DB::setDefaultConnection($source);
            DB::purge($connection);
        }
    }
}
