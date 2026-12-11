<?php

use App\Settings\SocialProfileSettings;
use App\Settings\SiteSettings;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;

return [
    'settings' => [SocialProfileSettings::class, SiteSettings::class],
    'repositories' => [
        'database' => [
            'type' => DatabaseSettingsRepository::class,
            'table' => 'app_setting_values',
        ],
    ],
];
