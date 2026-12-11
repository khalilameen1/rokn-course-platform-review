<?php

declare(strict_types=1);

namespace App\Settings;

use App\Services\PublicAppSettingsService;
use Spatie\LaravelSettings\Settings;

final class SocialProfileSettings extends Settings
{
    public ?string $facebook_url = null;
    public ?string $youtube_url = null;
    public ?string $instagram_url = null;
    public ?string $tiktok_url = null;
    public ?string $whatsapp_url = null;
    public ?string $telegram_url = null;

    public static function group(): string
    {
        return 'social_profiles';
    }

    public function save(): self
    {
        parent::save();
        PublicAppSettingsService::invalidate();

        return $this;
    }
}
