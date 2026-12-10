<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AppVersion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class AppReleasePolicyService
{
    public const VERSION_PATTERN = '/^\d+(?:\.\d+){1,3}$/';

    public static function requiresDownloadUrl(bool $active, bool $forced): bool
    {
        return $active || $forced;
    }

    public const CHANNEL_PLAY = 'play';

    public const CHANNEL_DIRECT = 'direct';

    public const CHANNEL_APP_STORE = 'appstore';

    /** @return list<string> */
    public function channels(): array
    {
        return [self::CHANNEL_PLAY, self::CHANNEL_DIRECT, self::CHANNEL_APP_STORE];
    }

    public function platformForChannel(string $channel): ?string
    {
        return match ($channel) {
            self::CHANNEL_PLAY, self::CHANNEL_DIRECT => 'android',
            self::CHANNEL_APP_STORE => 'ios',
            default => null,
        };
    }

    /** @return list<string> */
    public function channelsForPlatform(string $platform): array
    {
        return array_values(array_filter(
            $this->channels(),
            fn (string $channel): bool => $this->platformForChannel($channel) === $platform,
        ));
    }

    public static function invalidDownloadUrlMessage(string $channel): string
    {
        return match ($channel) {
            'play' => 'استخدم صفحة تطبيق ركن الصحيحة على Google Play',
            'appstore' => 'استخدم صفحة تطبيق ركن على App Store',
            'direct' => 'استخدم رابط APK مباشرًا على rokn.app',
            default => 'رابط التحديث لا يطابق قناة التوزيع',
        };
    }

    public function isAllowedDownloadUrl(string $channel, mixed $value): bool
    {
        if (! is_string($value) || mb_strlen(trim($value)) > config('learner_contracts.app_release.download_url_length')) {
            return false;
        }
        $parts = parse_url(trim($value));
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        parse_str((string) ($parts['query'] ?? ''), $query);

        $routes = config('learner_contracts.app_release.download_routes');

        return match ($channel) {
            self::CHANNEL_PLAY => $host === $routes['play']['host']
                && rtrim($path, '/') === $routes['play']['path']
                && hash_equals(
                    trim((string) config('app_links.android_package', 'com.rokn')),
                    trim((string) ($query['id'] ?? '')),
                ),
            self::CHANNEL_APP_STORE => $host === $routes['appstore']['host']
                && preg_match('#'.$routes['appstore']['path_pattern'].'#i', $path, $match) === 1
                && $match[1] === config('learner_contracts.app_release.apple_store_id'),
            self::CHANNEL_DIRECT => in_array($host, $routes['direct']['hosts'], true)
                && str_ends_with(strtolower($path), $routes['direct']['extension']),
            default => false,
        };
    }

    /** @return Collection<int, AppVersion> */
    public function activeVersions(string $platform, string $channel): Collection
    {
        if ($this->platformForChannel($channel) !== $platform) {
            return collect();
        }

        return AppVersion::query()
            ->where('platform', $platform)
            ->where('distribution_channel', $channel)
            ->where('is_active', true)
            ->where($this->buildIdentifier($platform), '>', 0)
            ->get()
            // A malformed stored link must not turn into a forced-update wall.
            ->filter(fn (AppVersion $version): bool => $this->isUsableRelease($version))
            ->values();
    }

    public function isUsableRelease(AppVersion $version): bool
    {
        $platform = (string) $version->platform;
        $channel = (string) $version->distribution_channel;
        $identifier = $this->buildIdentifier($platform);

        return $this->platformForChannel($channel) === $platform
            && (int) $version->{$identifier} > 0
            && $this->isAllowedDownloadUrl($channel, $version->download_url);
    }

    public function buildIdentifier(string $platform): string
    {
        return $platform === 'ios' ? 'build_number' : 'version_code';
    }

    /** @return array{required: list<string>, platforms: list<string>, unsupported: list<string>} */
    public function launchChannelConfiguration(): array
    {
        $configured = array_unique(array_filter(array_map(
            static fn (string $channel): string => strtolower(trim($channel)),
            (array) config('mobile_contract.launch_channels', []),
        ), static fn (string $channel): bool => $channel !== ''));
        $supported = $this->channels();
        $required = array_values(array_intersect($supported, $configured));

        return [
            'required' => $required,
            'platforms' => array_values(array_unique(array_filter(array_map($this->platformForChannel(...), $required)))),
            'unsupported' => array_values(array_diff($configured, $supported)),
        ];
    }

    /** @return array{ready: bool, required_channels: list<string>, unsupported_channels: list<string>, channels: array<string, array{ready: bool, reason: ?string, release_id: ?int}>} */
    public function launchReadiness(): array
    {
        $configuration = $this->launchChannelConfiguration();
        $required = $configuration['required'];
        $statuses = [];

        foreach ($this->channels() as $channel) {
            $status = ['ready' => false, 'reason' => null, 'release_id' => null];
            try {
                if (! Schema::hasTable('app_versions')
                    || ! Schema::hasColumn('app_versions', 'distribution_channel')) {
                    $status['reason'] = 'schema_missing';
                } else {
                    $identifier = $this->buildIdentifier((string) $this->platformForChannel($channel));
                    /** @var AppVersion|null $release */
                    $release = AppVersion::query()
                        ->where('platform', $this->platformForChannel($channel))
                        ->where('distribution_channel', $channel)
                        ->where('is_active', true)
                        ->where($identifier, '>', 0)
                        ->orderByDesc($identifier)
                        ->orderByDesc('id')
                        ->first();

                    if (! $release) {
                        $status['reason'] = 'no_active_release';
                    } elseif (! $this->isAllowedDownloadUrl($channel, $release->download_url)) {
                        $status['reason'] = 'invalid_download_url';
                        $status['release_id'] = (int) $release->id;
                    } else {
                        $status = [
                            'ready' => true,
                            'reason' => null,
                            'release_id' => (int) $release->id,
                        ];
                    }
                }
            } catch (Throwable) {
                $status['reason'] = 'check_failed';
            }
            $statuses[$channel] = $status;
        }

        return [
            'ready' => $configuration['unsupported'] === [] && $required !== []
                && collect($required)->every(fn (string $channel): bool => $statuses[$channel]['ready']),
            'required_channels' => $required,
            'unsupported_channels' => $configuration['unsupported'],
            'channels' => $statuses,
        ];
    }
}
