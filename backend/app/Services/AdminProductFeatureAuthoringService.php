<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductFeatureFlag;
use App\Support\AdminSingletonLock;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AdminProductFeatureAuthoringService
{
    public const MIN_REASON_LENGTH = 8;

    public const MAX_REASON_LENGTH = 255;

    public function __construct(private readonly ProductFeatureFlagService $features) {}

    /** @param array<string, mixed> $validated Validated editor fields including editor_version. */
    public function update(string $feature, array $validated, string $owner): void
    {
        $this->write($feature, $validated, $owner, BusinessClock::localInputToUtc($validated['expires_at'] ?? null), (string) $validated['editor_version']);
    }

    public function updateFromConsole(string $feature, bool $enabled, int $rollout, string $owner, string $reason, ?CarbonImmutable $expiresAt): void
    {
        $this->write($feature, [
            'enabled' => $enabled,
            'rollout_percentage' => $rollout,
            'reason' => $reason,
            'expires_at' => $expiresAt,
        ], $owner, $expiresAt, null);
    }

    private function write(string $feature, array $decision, string $owner, ?CarbonImmutable $expiresAt, ?string $editorVersion): void
    {
        abort_unless(array_key_exists($feature, config('product_features.definitions', [])), 404);
        $reason = trim((string) $decision['reason']);
        Validator::make(['reason' => $reason, 'owner' => $owner], [
            'reason' => ['required', 'string', 'min:'.self::MIN_REASON_LENGTH, 'max:'.self::MAX_REASON_LENGTH],
            'owner' => ['required', 'string', 'max:255'],
        ])->validate();

        DB::transaction(function () use ($feature, $decision, $owner, $reason, $expiresAt, $editorVersion): void {
            AdminSingletonLock::acquire('product-feature:'.$feature);
            $flag = ProductFeatureFlag::query()->where('key', $feature)->lockForUpdate()->first();
            if ($editorVersion !== null && ! hash_equals(
                $this->features->editorVersion($feature, $flag),
                $editorVersion
            )) {
                throw ValidationException::withMessages([
                    'editor_version' => ["تغيّر قرار تشغيل الميزة منذ فتح الصفحة\nأعد تحميلها قبل الحفظ"],
                ]);
            }
            $effectiveExpiry = array_key_exists('expires_at', $decision) ? $expiresAt : $flag?->expires_at;
            if ($effectiveExpiry !== null && ! $effectiveExpiry->isAfter(BusinessClock::utcNow())) {
                throw ValidationException::withMessages([
                    'expires_at' => 'وقت انتهاء الميزة يجب أن يكون في المستقبل',
                ]);
            }

            ($flag ?? new ProductFeatureFlag(['key' => $feature]))->fill([
                'enabled' => (bool) $decision['enabled'],
                'rollout_percentage' => (int) $decision['rollout_percentage'],
                'owner' => $owner,
                'reason' => $reason,
                'expires_at' => $effectiveExpiry,
            ])->save();
        }, 3);
    }
}
