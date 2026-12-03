<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Bearer-only receipts expire. A device recovery key can also identify its own anonymized account. */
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

    public function recoveryAddress(#[\SensitiveParameter] ?string $bearer, mixed $deviceKey): ?string
    {
        if (! $bearer || ! is_string($deviceKey) || ! Str::isUuid($deviceKey)) {
            return null;
        }

        return $this->digest($bearer.'|device|'.$deviceKey).'@deleted.rokn.local';
    }

    public function confirmed(#[\SensitiveParameter] ?string $bearer, mixed $deviceKey = null): bool
    {
        $address = $this->recoveryAddress($bearer, $deviceKey);
        if ($address !== null && User::onlyTrashed()->where('email', $address)->exists()) {
            return true;
        }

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
