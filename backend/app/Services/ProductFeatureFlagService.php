<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductFeatureFlag;
use App\Support\AdminEditorVersion;
use App\Support\DatabaseCapabilities;
use App\Support\InstallationId;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Laravel\Pennant\Drivers\ArrayDriver;
use Throwable;

final class ProductFeatureFlagService
{
    /** @return array<string, array{default_enabled: bool, safe_default: bool, description: string}> */
    private function definitions(): array
    {
        return collect(config('product_features.definitions', []))
            ->mapWithKeys(fn (array $definition, string $key): array => [
                $key => [
                    'default_enabled' => (bool) ($definition['default_enabled'] ?? false),
                    'safe_default' => (bool) ($definition['safe_default'] ?? false),
                    'description' => (string) ($definition['description'] ?? $key),
                ],
            ])
            ->all();
    }

    /**
     * Null means the control-plane could not be read. An empty collection is a
     * valid configuration that intentionally uses the declared defaults.
     * Keeping those states distinct prevents a database/migration outage from
     * silently enabling paid or provider-backed mutations.
     *
     * @return Collection<string, ProductFeatureFlag>|null
     */
    private function rows(): ?Collection
    {
        try {
            if (! DatabaseCapabilities::hasTable('product_feature_flags')) {
                return null;
            }

            return ProductFeatureFlag::query()
                ->whereIn('key', array_keys($this->definitions()))
                ->get()
                ->keyBy('key');
        } catch (Throwable) {
            return null;
        }
    }

    public function enabled(string $key, int|string|null $subject = null): bool
    {
        $definitions = $this->definitions();
        if (! array_key_exists($key, $definitions)) {
            return false;
        }
        if ($this->suspendedByRecovery($key)) {
            return false;
        }
        $rows = $this->rows();
        $state = $this->resolvedState($key, $definitions[$key], $rows?->get($key), $rows !== null);
        $bucket = $subject === null || trim((string) $subject) === '' ? null : $this->bucket($key, (string) $subject);

        return $this->rolloutDriver([$key => $state])->get($key, $bucket);
    }

    /** A snapshot owns its resolvers so a dashboard change takes effect on the next read. */
    private function rolloutDriver(array $states): ArrayDriver
    {
        $resolvers = [];
        foreach ($states as $key => $state) {
            $resolvers[$key] = static fn (?int $bucket): bool => $state['enabled']
                && ($state['rollout_percentage'] >= 100 || ($bucket !== null && $bucket < $state['rollout_percentage']));
        }

        return new ArrayDriver(app('events'), $resolvers);
    }

    /** @return array{contract_version: int, version: string, ttl_seconds: int, expires_at: string, flags: array<string, bool>} */
    public function clientSnapshot(int|string $subject): array
    {
        // Integer support remains for internal diagnostics and focused tests.
        // Public clients never choose it; the controller passes a server-built subject.
        $definitions = $this->definitions();
        $rows = $this->rows();
        $configurationAvailable = $rows !== null;
        $rows ??= collect();
        $flags = [];
        $versionSource = [];
        $states = [];
        $buckets = [];

        foreach ($definitions as $key => $definition) {
            $bucket = is_int($subject)
                ? max(0, min(99, $subject))
                : $this->bucket($key, (string) $subject);
            $row = $rows->get($key);
            $state = $this->resolvedState($key, $definition, $row, $configurationAvailable);
            $expired = $state['expired'];
            $enabled = $state['enabled'];
            $rollout = $state['rollout_percentage'];
            $states[$key] = $state;
            $buckets[$key] = $bucket;
            $versionSource[$key] = [
                $configurationAvailable,
                $enabled, $rollout, $expired, $row?->updated_at?->getTimestamp() ?? 0,
            ];
        }

        $driver = $this->rolloutDriver($states);
        foreach ($buckets as $key => $bucket) {
            $flags[$key] = $driver->get($key, $bucket);
        }

        $disasterRecoveryMode = (bool) config('operations.disaster_recovery_mode', false);
        $versionSource['runtime'] = ['disaster_recovery_mode' => $disasterRecoveryMode];

        $ttl = max(60, (int) config('product_features.client_ttl_seconds', 300));

        return [
            'contract_version' => 1,
            'version' => hash('sha256', json_encode($versionSource, JSON_THROW_ON_ERROR)),
            'ttl_seconds' => $ttl,
            'expires_at' => now()->addSeconds($ttl)->toIso8601String(),
            'flags' => $flags,
        ];
    }

    public function subjectForRequest(Request $request): string
    {
        $installation = InstallationId::fromRequest($request, canonicalOnly: true);
        if ($installation !== null) {
            return 'installation:'.$installation;
        }

        $userId = $request->user('api')?->getAuthIdentifier();
        if ($userId !== null) {
            return 'user:'.(string) $userId;
        }

        return 'anonymous:'.hash(
            'sha256',
            (string) $request->ip().'|'.(string) $request->userAgent()
        );
    }

    /** @return array<string, array{enabled: bool, rollout_percentage: int, owner: ?string, reason: ?string, expires_at: ?string, expired: bool, safe_default: bool, description: string, editor_version: string}> */
    public function operationalSnapshot(): array
    {
        $rows = $this->rows();
        $configurationAvailable = $rows !== null;
        $rows ??= collect();
        $result = [];
        foreach ($this->definitions() as $key => $definition) {
            $row = $rows->get($key);
            $state = $this->resolvedState($key, $definition, $row, $configurationAvailable);
            $result[$key] = [
                'enabled' => $state['enabled'],
                'rollout_percentage' => $state['rollout_percentage'],
                'owner' => $row?->owner,
                'reason' => $configurationAvailable
                    ? $row?->reason
                    : 'Feature control is unavailable; safe defaults are active.',
                'expires_at' => $row?->expires_at?->toIso8601String(),
                'expired' => $state['expired'],
                'safe_default' => $definition['safe_default'],
                'description' => $definition['description'],
                'editor_version' => $this->editorVersion($key, $row),
            ];
        }

        return $result;
    }

    /**
     * Effective policy before subject bucketing, shared by the server, client and dashboard.
     * Expired decisions no longer control rollout: the declared fallback applies to everyone.
     *
     * @param  array{default_enabled: bool, safe_default: bool, description: string}  $definition
     * @return array{enabled: bool, rollout_percentage: int, expired: bool}
     */
    private function resolvedState(string $key, array $definition, ?ProductFeatureFlag $row, bool $available): array
    {
        $expired = $row?->expires_at?->isPast() ?? false;
        $fallback = ! $available || $expired;

        return [
            'enabled' => ! $this->suspendedByRecovery($key) && ($fallback
                ? $definition['safe_default'] : ($row ? (bool) $row->enabled : $definition['default_enabled'])),
            'rollout_percentage' => $fallback || ! $row ? 100 : max(0, min(100, (int) $row->rollout_percentage)),
            'expired' => $expired,
        ];
    }

    private function suspendedByRecovery(string $key): bool
    {
        return $key === 'checkout' && (bool) config('operations.disaster_recovery_mode', false);
    }

    public function editorVersion(string $key, ?ProductFeatureFlag $flag): string
    {
        if (! $flag) {
            return hash('sha256', 'product-feature:missing:'.$key);
        }

        return AdminEditorVersion::for($flag, [
            'key', 'enabled', 'rollout_percentage', 'owner', 'reason', 'expires_at',
        ]);
    }

    private function bucket(string $key, string $subject): int
    {
        return (int) (hexdec(substr(hash('sha256', $key.'|'.$subject), 0, 8)) % 100);
    }
}
