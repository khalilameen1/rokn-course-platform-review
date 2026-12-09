<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use App\Support\ProductionHost;

/** Resolves provider and delivery configuration; never performs remote IO. */
class BunnyConfiguration
{
    public const LIBRARY_ID_MAX_LENGTH = 40;

    public const LIBRARY_ID_PATTERN = '/^\d+$/';

    public const HOSTNAME_MAX_LENGTH = 253;

    public const HOSTNAME_PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i';

    public const SECRET_MAX_LENGTH = 4096;

    private ?Setting $settings = null;

    /** @return list<string> */
    public static function libraryIdRules(): array
    {
        return ['nullable', 'string', 'max:'.self::LIBRARY_ID_MAX_LENGTH, 'regex:'.self::LIBRARY_ID_PATTERN];
    }

    /**
     * Get the current settings
     */
    private function getSettings(): ?Setting
    {
        if ($this->settings === null) {
            $this->settings = Setting::first();
        }

        return $this->settings;
    }

    /**
     * Check if Bunny.net integration is enabled
     */
    public function isEnabled(): bool
    {
        return (bool) $this->getSettings()?->bunny_enabled
            && filled($this->getApiKey()) && filled($this->getLibraryId());
    }

    public static function forSettings(Setting $settings): self
    {
        $configuration = new self;
        $configuration->settings = $settings;

        return $configuration;
    }

    /**
     * Get the API key
     */
    public function getApiKey(): ?string
    {
        return config('bunny.stream_api_key')
            ?: $this->getSettings()?->bunny_api_key_secret
            ?: $this->getSettings()?->bunny_api_key;
    }

    /**
     * Get the library ID
     */
    public function getLibraryId(): ?string
    {
        return config('bunny.library_id') ?: $this->getSettings()?->bunny_library_id;
    }

    /**
     * Get the CDN hostname
     */
    public function getCdnHostname(): ?string
    {
        return $this->validHostname(
            config('bunny.cdn_hostname') ?: $this->getSettings()?->bunny_cdn_hostname
        );
    }

    /**
     * Get the storage zone name
     */
    public function getStorageZoneName(): ?string
    {
        return config('bunny.storage_zone') ?: $this->getSettings()?->bunny_storage_zone_name;
    }

    /**
     * Get the storage password (API Key for storage)
     */
    public function getStoragePassword(): ?string
    {
        return config('bunny.storage_password')
            ?: $this->getSettings()?->bunny_storage_password_secret
            ?: $this->getSettings()?->bunny_storage_password;
    }

    public function getStorageCdnHostname(): ?string
    {
        return $this->validHostname(config('bunny.storage_cdn_hostname'));
    }

    private function validHostname(mixed $value): ?string
    {
        $hostname = strtolower(trim((string) $value));

        // Refuse schemes, ports, paths and user info before a configured value
        // can become the authority of a signed URL.
        return strlen($hostname) <= self::HOSTNAME_MAX_LENGTH && preg_match(self::HOSTNAME_PATTERN, $hostname) === 1
            ? $hostname
            : null;
    }

    public function getStorageSecurityKey(): ?string
    {
        $key = trim((string) config('bunny.storage_token_auth_key'));

        return $key !== '' ? $key : null;
    }

    /** @return array{stream: bool, upload: bool, playback: bool, signing: bool, assets: bool} */
    public function readiness(): array
    {
        try {
            return $this->configuredReadiness();
        } catch (\Throwable) {
            return array_fill_keys(['stream', 'upload', 'playback', 'signing', 'assets'], false);
        }
    }

    /** @return array{stream: bool, upload: bool, playback: bool, signing: bool, assets: bool} */
    private function configuredReadiness(): array
    {
        $enabled = (bool) $this->getSettings()?->bunny_enabled;
        $stream = $this->isEnabled();

        return [
            'stream' => $stream,
            'upload' => $stream && (int) config('bunny.connect_timeout_seconds', 0) > 0
                && (int) config('bunny.upload_timeout_seconds', 0) >= 60,
            'playback' => $enabled && ProductionHost::bare((string) $this->getCdnHostname()),
            'signing' => $enabled && filled($this->getSecurityKey()),
            'assets' => $enabled && filled($this->getStorageZoneName())
                && filled($this->getStoragePassword())
                && ProductionHost::bare((string) $this->getStorageCdnHostname())
                && filled($this->getStorageSecurityKey()),
        ];
    }

    public function getSecurityKey(): ?string
    {
        return config('bunny.token_auth_key')
            ?: $this->getSettings()?->bunny_security_key_secret;
    }
}
