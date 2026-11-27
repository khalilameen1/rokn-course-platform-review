<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Short-lived proof of a committed deletion for the now-revoked bearer. */
final class AccountDeletionReceiptService
{
    public function recordWithinDeletion(#[\SensitiveParameter] string $bearer): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Deletion confirmation must share the account transaction.');
        }

        DB::table('account_deletion_receipts')->insert([
            'token_digest' => $this->digest($bearer),
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    public function confirmed(#[\SensitiveParameter] ?string $bearer): bool
    {
        return $bearer !== null && $bearer !== ''
            && DB::table('account_deletion_receipts')
                ->where('token_digest', $this->digest($bearer))
                ->where('expires_at', '>', now())
                ->exists();
    }

    private function digest(#[\SensitiveParameter] string $bearer): string
    {
        return hash_hmac('sha256', 'account-deletion|'.$bearer, (string) config('app.key'));
    }
}
