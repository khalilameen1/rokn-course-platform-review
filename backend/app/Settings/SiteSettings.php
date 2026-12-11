<?php

declare(strict_types=1);

namespace App\Settings;

use App\Services\PublicAppSettingsService;
use Spatie\LaravelSettings\Settings;

final class SiteSettings extends Settings
{
    public ?string $site_name_ar = null;
    public ?string $site_name_en = null;
    public ?string $email = null;
    public ?string $phone = null;
    public ?string $seo_meta_title_ar = null;
    public ?string $seo_meta_description_ar = null;
    public ?string $seo_meta_title_en = null;
    public ?string $seo_meta_description_en = null;
    public ?string $support_whatsapp_url = null;
    public bool $english_translation = false;

    public static function group(): string
    {
        return 'site';
    }

    public function save(): self
    {
        parent::save();
        PublicAppSettingsService::invalidate();

        return $this;
    }
}
