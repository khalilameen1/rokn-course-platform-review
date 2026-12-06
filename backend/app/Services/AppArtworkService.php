<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DesignSetting;

/** Dashboard-owned artwork, shared by public settings and level fallbacks. */
final class AppArtworkService
{
    private ?array $levelUrls = null;

    public function forget(): void
    {
        $this->levelUrls = null;
    }

    /** @return array<string,array{label:string,file:string}> */
    public static function assets(): array
    {
        return config('learner_contracts.app_artwork.assets');
    }

    /** @return array<string, string> */
    public function urls(?DesignSetting $settings = null): array
    {
        $settings ??= DesignSetting::getDefaultSettings();
        $urls = [];
        foreach (self::assets() as $key => $asset) {
            $urls[$key] = $settings->getAttribute($key.'_image_url')
                ?: asset('assets/app-artwork/v1/'.$asset['file']);
        }

        return $urls;
    }

    /** Known shipped artwork only; dashboard uploads never inherit its padding. */
    public function defaultUrls(?DesignSetting $settings = null): array
    {
        $settings ??= DesignSetting::getDefaultSettings();
        $urls = [];
        foreach (self::assets() as $key => $asset) {
            if (! $settings->getAttribute($key.'_image_url')) {
                $urls[$key] = asset('assets/app-artwork/v1/'.$asset['file']);
            }
        }

        return $urls;
    }

    public function levelDefault(int $order): string
    {
        $levels = config('learner_contracts.app_artwork.badge_levels');
        $key = $levels[max(0, $order - 1)] ?? $levels[array_key_last($levels)];
        $this->levelUrls ??= $this->urls();

        return $this->levelUrls[$key];
    }
}
