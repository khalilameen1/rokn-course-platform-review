<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PortfolioShareIdentityService
{
    public function ensure(User $user): string
    {
        $existing = trim((string) $user->portfolio_slug);
        if ($this->isValidUnlistedSlug($existing)) {
            return $existing;
        }

        return DB::transaction(function () use ($user): string {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $slug = trim((string) $locked->portfolio_slug);
            if (! $this->isValidUnlistedSlug($slug)) {
                $slug = 'rokn-'.str_replace('-', '', Str::uuid()->toString());
                $locked->forceFill(['portfolio_slug' => $slug])->save();
            }
            $user->setRawAttributes($locked->getAttributes(), true);

            return $slug;
        }, 3);
    }

    public function isValidUnlistedSlug(string $slug): bool
    {
        $slug = strtolower(trim($slug));

        return preg_match('/^rokn-[a-z0-9]{24}$/', $slug) === 1
            || preg_match('/^rokn-[a-f0-9]{32}$/', $slug) === 1;
    }
}
