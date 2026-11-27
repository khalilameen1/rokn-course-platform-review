<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\InsufficientWalletBalanceException;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class WalletCurrentLedgerMysqlTest extends TestCase
{
    public function test_a_wallet_write_uses_the_current_ledger_with_an_older_outer_snapshot(): void
    {
        if (! filter_var(env('ROKN_REQUIRE_MYSQL_CONTRACT_TEST'), FILTER_VALIDATE_BOOL)) {
            self::markTestSkipped('This wallet isolation contract requires MySQL.');
        }

        $writerName = DB::getDefaultConnection();
        $writer = DB::connection($writerName);
        self::assertSame('testing', app()->environment());
        self::assertSame('mysql', $writer->getDriverName());
        self::assertMatchesRegularExpression('/(?:^|_)test(?:_|$)/i', $writer->getDatabaseName());

        $readerName = 'wallet_snapshot_reader';
        config(['database.connections.'.$readerName => [
            ...$writer->getConfig(),
            'isolation_level' => 'REPEATABLE READ',
        ]]);
        $reader = DB::connection($readerName);
        $wallet = app(WalletService::class);
        $user = User::query()->forceCreate(['name' => 'Wallet isolation fixture', 'role' => 'client', 'active' => true]);

        try {
            $wallet->credit($user->id, 100, 'mysql_wallet_fixture', 'credit');
            $reader->beginTransaction();
            self::assertSame(1, $reader->table('wallet_transactions')->where('user_id', $user->id)->count());

            $winner = $wallet->debit($user->id, 80, 'mysql_wallet_fixture', 'winner');
            DB::setDefaultConnection($readerName);
            // The reader's snapshot predates the winner, even though it can
            // now lock the current user and see the updated balance.
            self::assertSame(1, $reader->table('wallet_transactions')->where('user_id', $user->id)->count());
            $replay = $wallet->debit($user->id, 80, 'mysql_wallet_fixture', 'winner');
            self::assertSame($winner->id, $replay->id);

            try {
                $wallet->debit($user->id, 80, 'mysql_wallet_fixture', 'second');
                self::fail('The stale transaction must not authorize another debit.');
            } catch (InsufficientWalletBalanceException $exception) {
                self::assertSame(20, $exception->balance);
            }

            self::assertSame(20, (int) $writer->table('users')->where('id', $user->id)->value('wallet_coins'));
            self::assertSame(1, $writer->table('wallet_transactions')
                ->where('user_id', $user->id)
                ->where('direction', WalletTransaction::DIRECTION_DEBIT)
                ->count());
        } finally {
            DB::setDefaultConnection($writerName);
            if ($reader->transactionLevel() > 0) {
                $reader->rollBack();
            }
            DB::purge($readerName);
            $writer->table('wallet_transactions')->where('user_id', $user->id)->delete();
            $writer->table('users')->where('id', $user->id)->delete();
        }
    }
}
