<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Health\Checks\Checks\CacheCheck;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Enums\Status;
use Throwable;

final class OperationalHealthReadiness
{
    public function __construct(
        private readonly ProductionCapabilityService $capabilities,
        private readonly AppReleasePolicyService $releasePolicy,
        private readonly ProductSchemaReadiness $schema,
    ) {}

    /** @return array<string, bool> */
    public function trafficChecks(): array
    {
        return [
            'database' => $this->databaseIsReady(),
            'critical_schema' => $this->criticalSchemaIsReady(),
            'social_oauth_storage' => $this->tableExists('social_oauth_attempts'),
            'identity_contract' => $this->capabilities->socialHandoffIsReady(),
            'cache' => $this->cacheIsReady(),
        ];
    }

    /**
     * The deployment gate is stricter than traffic readiness and does not
     * treat dashboard monitoring setup as a deployment prerequisite.
     *
     * @return array{ready: bool, checks: array<string, bool>, optional_checks: array<string, bool>, mobile_release: array, capability_report: array}
     */
    public function launchReport(): array
    {
        $report = $this->capabilities->report();
        $mobileRelease = $this->releasePolicy->launchReadiness();
        $launchChannels = array_values((array) ($report['launch_channels'] ?? []));
        $checks = [
            ...$this->trafficChecks(),
            'product_schema' => $this->launchSchemaIsReady(),
            'bunny_stream' => (bool) data_get($report, 'capabilities.bunny.stream.ready'),
            'bunny_upload' => (bool) data_get($report, 'capabilities.bunny.upload.ready'),
            'bunny_playback' => (bool) data_get($report, 'capabilities.bunny.playback.ready'),
            'bunny_signing' => (bool) data_get($report, 'capabilities.bunny.signing.ready'),
            'bunny_assets' => (bool) data_get($report, 'capabilities.bunny.assets.ready'),
            'payment' => (bool) data_get($report, 'capabilities.payment.ready'),
            'ai' => (bool) data_get($report, 'capabilities.ai.ready'),
            'mail' => (bool) data_get($report, 'capabilities.mail.ready'),
            'push' => (bool) data_get($report, 'capabilities.push.ready'),
            'chatwoot' => (bool) data_get($report, 'capabilities.chatwoot.ready'),
            'social_callbacks' => (bool) data_get($report, 'capabilities.social.callbacks.ready'),
            'social_handoff' => (bool) data_get($report, 'capabilities.social.handoff.ready'),
            'app_links' => (bool) data_get($report, 'capabilities.app_links.ready'),
            'queue' => (bool) data_get($report, 'capabilities.queue.ready'),
            'recovery' => (bool) data_get($report, 'capabilities.recovery.ready'),
            'mobile_release' => $mobileRelease['ready'],
        ];
        if (in_array(AppReleasePolicyService::CHANNEL_DIRECT, $launchChannels, true)) {
            $checks['payment_kashier'] = (bool) data_get($report, 'capabilities.payment.kashier.ready');
        }
        if (in_array(AppReleasePolicyService::CHANNEL_PLAY, $launchChannels, true)) {
            $checks['payment_google_play'] = (bool) data_get($report, 'capabilities.payment.google_play.ready');
        }
        if (in_array(AppReleasePolicyService::CHANNEL_APP_STORE, $launchChannels, true)) {
            $checks['payment_app_store'] = (bool) data_get($report, 'capabilities.payment.app_store.ready');
        }
        if (array_intersect([
            AppReleasePolicyService::CHANNEL_DIRECT,
            AppReleasePolicyService::CHANNEL_PLAY,
        ], $launchChannels) !== []) {
            $checks['app_links_android'] = (bool) data_get($report, 'capabilities.app_links.android.ready');
        }
        if (in_array(AppReleasePolicyService::CHANNEL_APP_STORE, $launchChannels, true)) {
            $checks['app_links_apple'] = (bool) data_get($report, 'capabilities.app_links.apple.ready');
        }
        foreach ((array) data_get($report, 'capabilities.social.declared_providers', []) as $provider) {
            $checks['social_'.$provider] = (bool) data_get($report, "capabilities.social.{$provider}.ready");
        }
        $optionalChecks = collect(array_keys(SocialAuthProviderRegistry::LABELS))
            ->reject(fn (string $provider): bool => array_key_exists('social_'.$provider, $checks))
            ->mapWithKeys(fn (string $provider): array => [
                'social_'.$provider => (bool) data_get($report, "capabilities.social.{$provider}.ready"),
            ])
            ->all();
        foreach ([
            'payment_kashier' => 'capabilities.payment.kashier.ready',
            'payment_google_play' => 'capabilities.payment.google_play.ready',
            'payment_app_store' => 'capabilities.payment.app_store.ready',
            'app_links_android' => 'capabilities.app_links.android.ready',
            'app_links_apple' => 'capabilities.app_links.apple.ready',
        ] as $name => $path) {
            if (! array_key_exists($name, $checks)) {
                $optionalChecks[$name] = (bool) data_get($report, $path);
            }
        }
        $ready = ! in_array(false, $checks, true);

        return [
            'ready' => $ready,
            'checks' => $checks,
            'optional_checks' => $optionalChecks,
            'mobile_release' => $mobileRelease,
            'capability_report' => $report,
        ];
    }

    private function databaseIsReady(): bool
    {
        try {
            // A cached PDO handle still exists after its connection goes stale.
            return DatabaseCheck::new()->run()->status->equals(Status::ok())
                && (int) DB::scalar('SELECT 1') === 1;
        } catch (Throwable $exception) {
            return false;
        }
    }

    private function cacheIsReady(): bool
    {
        try {
            return CacheCheck::new()->run()->status->equals(Status::ok());
        } catch (Throwable $exception) {
            return false;
        }
    }

    private function tableExists(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (Throwable $exception) {
            return false;
        }
    }

    private function criticalSchemaIsReady(): bool
    {
        return $this->cachedSchemaCheck($this->schema->cacheKey(launch: false), $this->schema->trafficIsReady(...));
    }

    private function launchSchemaIsReady(): bool
    {
        return $this->cachedSchemaCheck($this->schema->cacheKey(launch: true), fn (): bool => $this->schema->failures() === []);
    }

    private function cachedSchemaCheck(string $key, Closure $scan): bool
    {
        $check = static function () use ($scan): bool {
            try {
                return $scan();
            } catch (Throwable) {
                return false;
            }
        };

        try {
            return (bool) Cache::remember($key, 60, $check);
        } catch (Throwable) {
            return $check();
        }
    }
}
