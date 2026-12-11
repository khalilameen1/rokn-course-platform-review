<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\ApiToken;
use App\Models\User;

/** Device-session restrictions applied after Sanctum authenticates the bearer. */
final class ApiTokenPolicy
{
    public function __invoke(ApiToken $token, bool $valid): bool
    {
        if ($token->revoked_at !== null || $token->hasExpired()) {
            return false;
        }

        $owner = $token->tokenable;
        if (! $owner instanceof User || ! $owner->active || ($token->auth_provider !== null && ! $owner->isStudent())) {
            $token->revoke();

            return false;
        }

        if (! $valid) {
            return false;
        }

        if ($token->accessHasExpired()) {
            request()->attributes->set('rokn_access_token_expired', true);

            return false;
        }

        if ($token->shouldExtendLife()) {
            $token->forceFill([
                'expired_at' => now()->addDays((int) config('multiple-tokens-auth.token.life_length', 60)),
            ])->save();
        }

        if ($token->last_used_at === null || $token->last_used_at->lte(now()->subMinutes(5))) {
            $usedAt = now();
            ApiToken::query()->whereKey($token->getKey())
                ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<=', now()->subMinutes(5)))
                ->update(['last_used_at' => $usedAt]);
            $token->last_used_at = $usedAt;
        }

        request()->attributes->set('rokn_api_token', $token);

        return true;
    }
}
