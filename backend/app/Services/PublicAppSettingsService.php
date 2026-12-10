<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DesignSetting;
use App\Models\Setting;
use App\Settings\SocialProfileSettings;
use App\Settings\SiteSettings;
use App\Support\AfterCommitCacheInvalidation;
use App\Support\PhoneNumber;
use App\Support\RoknLocale;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class PublicAppSettingsService
{
    public const SOCIAL_URL_MAX_LENGTH = 2048;

    private const CACHE_KEY_PREFIX = 'public-app-settings:v9:';

    private const CACHE_GENERATION_KEY = 'public-app-settings:generation';

    /** @return array<string,string> */
    public static function socialChannels(): array
    {
        return config('learner_contracts.social_channels');
    }

    public static function socialFields(): array
    {
        return array_map(fn (string $channel): string => $channel.'_url', array_keys(self::socialChannels()));
    }

    private const SOCIAL_HOSTS = [
        'facebook' => ['facebook.com', 'fb.com'],
        'youtube' => ['youtube.com', 'youtu.be'],
        'instagram' => ['instagram.com'],
        'tiktok' => ['tiktok.com'],
        'telegram' => ['t.me', 'telegram.me'],
    ];

    public function __construct(private readonly AppReleaseChannelService $releases) {}

    /** @return array<string, mixed> */
    public function snapshot(?string $locale = null): array
    {
        $locale = RoknLocale::normalize($locale)
            ?? RoknLocale::normalize((string) config('app.locale'))
            ?? RoknLocale::ARABIC;

        $load = function () use ($locale): array {
            $general = Setting::query()->firstOrNew([]);
            $design = DesignSetting::getDefaultSettings();
            $site = new SiteSettings;
            $profiles = new SocialProfileSettings;
            $profileLinks = $profiles->toArray();
            $socialLinks = [];
            foreach (array_keys(self::socialChannels()) as $channel) {
                $value = $profileLinks[$channel.'_url'];
                $socialLinks[$channel] = $channel === 'whatsapp' ? $this->whatsAppUrl($value) : $this->socialUrl($channel, $value);
            }
            $supportWhatsApp = $this->supportWhatsAppUrl($site, $profiles);
            $releaseUrls = $this->releases->urls();

            $payload = [
                'name' => trim((string) (
                    $locale === 'en'
                        ? ($design->name_en ?: $design->name_ar ?: 'Rokn')
                        : ($design->name_ar ?: $design->name_en ?: 'ركن')
                )),
                'branding' => [
                    'logo_url' => $this->publicMediaUrl($design->logo_url),
                    'icon_url' => $this->publicMediaUrl($design->icon_url),
                    'home_background_url' => $this->publicMediaUrl($design->home_background_url),
                ],
                'artwork' => array_map(
                    fn (string $url): ?string => $this->publicMediaUrl($url),
                    app(AppArtworkService::class)->urls($design)
                ),
                // Additive source identity, not an administrator-selected fit
                // mode. Old clients still receive the same artwork URL map.
                'artwork_defaults' => array_map(
                    fn (string $url): ?string => $this->publicMediaUrl($url),
                    app(AppArtworkService::class)->defaultUrls($design)
                ),
                'social_media' => $socialLinks,
                'support_contacts' => [
                    'email' => filter_var($site->email, FILTER_VALIDATE_EMAIL)
                        ? strtolower(trim((string) $site->email))
                        : null,
                    'phone' => PhoneNumber::e164((string) $site->phone, allowEgyptianLocal: true),
                    'whatsapp' => $supportWhatsApp,
                ],
                'support_whatsapp_url' => $supportWhatsApp,
                'about_url' => route('about'),
                'contact_url' => route('contact'),
                'privacy_url' => route('privacy'),
                'terms_url' => route('terms'),
                'account_deletion_url' => route('account-deletion.show'),
                'android_app_url' => $releaseUrls['play'],
                'ios_app_url' => $releaseUrls['appstore'],
                'direct_android_app_url' => $releaseUrls['direct'],
                'coin_rules' => $general->how_to_use_coins,
            ];

            // The ETag is a content identity, not a timestamp hint. MySQL
            // timestamps commonly have one-second precision, so two valid
            // saves in the same second must still produce different revisions.
            $revision = hash('sha256', json_encode(
                [2, $payload],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ));

            return ['contract_version' => 2, 'revision' => $revision] + $payload;
        };

        try {
            $generation = (int) Cache::get(self::CACHE_GENERATION_KEY, 1);
            $key = self::CACHE_KEY_PREFIX.$generation.':'.$locale;
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            return $load();
        }

        $loadStarted = false;
        try {
            return Cache::lock("lock:{$key}", 10)->block(2, function () use (
                $key,
                $load,
                &$loadStarted
            ): array {
                $cached = Cache::get($key);
                if (is_array($cached)) {
                    return $cached;
                }

                $loadStarted = true;
                $settings = $load();
                try {
                    Cache::put($key, $settings, now()->addMinutes(5));
                } catch (Throwable) {
                    // The settings snapshot is complete; keep serving it if
                    // only the cache write failed.
                }

                return $settings;
            });
        } catch (Throwable $exception) {
            if ($loadStarted) {
                throw $exception;
            }

            return $load();
        }
    }

    public static function invalidate(): void
    {
        $forget = static function (): bool {
            Cache::add(self::CACHE_GENERATION_KEY, 1, now()->addYears(10));
            Cache::increment(self::CACHE_GENERATION_KEY);
            // Retire the pre-generation keys left by older deployments.
            $arabic = Cache::forget(self::CACHE_KEY_PREFIX.'ar');
            $english = Cache::forget(self::CACHE_KEY_PREFIX.'en');

            return $arabic || $english;
        };
        AfterCommitCacheInvalidation::run($forget, static fn (Throwable $exception) => report($exception));
    }

    public function socialUrl(string $channel, mixed $value): ?string
    {
        return $this->allowedHttpsUrl($value, self::SOCIAL_HOSTS[$channel] ?? []);
    }

    public function supportWhatsAppUrl(SiteSettings $site, SocialProfileSettings $profiles): ?string
    {
        return $this->whatsAppUrl($site->support_whatsapp_url)
            ?? $this->whatsAppUrl($profiles->whatsapp_url);
    }

    public function whatsAppUrl(mixed $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        $parts = filter_var($raw, FILTER_VALIDATE_URL) ? parse_url($raw) : false;
        if (is_array($parts)) {
            if (
                strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
                || ! in_array(strtolower((string) ($parts['host'] ?? '')), ['wa.me', 'www.wa.me'], true)
                || isset($parts['user'])
                || isset($parts['pass'])
            ) {
                return null;
            }
            $raw = trim((string) ($parts['path'] ?? ''), '/');
        }

        $number = PhoneNumber::e164($raw);

        return $number === null ? null : 'https://wa.me/'.substr($number, 1);
    }

    public function embedVideoUrl(mixed $value): ?string
    {
        $url = trim((string) $value);
        $parts = $url !== '' ? parse_url($url) : false;
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }
        $host = preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? ''))) ?? '';
        $path = trim((string) ($parts['path'] ?? ''), '/');
        parse_str($parts['query'] ?? '', $query);

        // MediaEmbed's youtube.xml and vimeo.xml path rules, restricted to our
        // two providers. See resources/legal/s9e-mediaembed-LICENSE.txt.
        if (in_array($host, ['youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'youtu.be'], true)) {
            $videoId = match (true) {
                $host === 'youtu.be' => $path,
                $path === 'watch' && $host !== 'youtube-nocookie.com' => $query['v'] ?? null,
                preg_match('~^(?:embed|live|shorts|v)/([-\w]+)$~D', $path, $match) === 1 => $match[1],
                default => null,
            };

            return is_string($videoId) && preg_match('/^[-a-zA-Z0-9_]{6,20}$/D', $videoId)
                ? 'https://www.youtube-nocookie.com/embed/'.$videoId : null;
        }

        if (! in_array($host, ['vimeo.com', 'player.vimeo.com'], true)
            || ! preg_match('~^(?:channels/[^/]+/|video/)?(?<id>[0-9]{5,15})(?:/(?<h>\w+))?$~D', $path, $match)) {
            return null;
        }
        $hash = $match['h'] ?? $query['h'] ?? null;
        if ($hash !== null && (! is_string($hash) || ! preg_match('/^\w+$/D', $hash))) {
            return null;
        }

        return 'https://player.vimeo.com/video/'.$match['id'].($hash === null ? '' : '?h='.$hash);
    }

    /** @param list<string> $allowedRoots */
    private function allowedHttpsUrl(mixed $value, array $allowedRoots = []): ?string
    {
        $url = trim((string) $value);
        $parts = $url !== '' ? parse_url($url) : false;
        if (
            ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return null;
        }
        if ($allowedRoots !== []) {
            $trusted = false;
            foreach ($allowedRoots as $root) {
                if ($host === $root || str_ends_with($host, '.'.$root)) {
                    $trusted = true;
                    break;
                }
            }
            if (! $trusted) {
                return null;
            }
        }

        return $url;
    }

    private function publicMediaUrl(mixed $value): ?string
    {
        $raw = trim((string) $value);
        if (str_starts_with($raw, '/') && ! str_starts_with($raw, '//')) {
            $raw = rtrim((string) config('app.url'), '/').'/'.ltrim($raw, '/');
        }
        $url = $this->allowedHttpsUrl($raw);
        if ($url === null) {
            return null;
        }
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $mediaHost = strtolower((string) parse_url($url, PHP_URL_HOST));

        $normaliseHost = static fn (string $host): string => preg_replace('/^www\./', '', $host) ?? $host;

        return $appHost !== '' && $normaliseHost($mediaHost) === $normaliseHost($appHost)
            ? $url
            : null;
    }
}
