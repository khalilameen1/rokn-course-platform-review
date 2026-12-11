<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\DesignSetting;

final class DesignSettingsEditorVersion
{
    public static function for(DesignSetting $settings): string
    {
        // Content identity detects changes even within the same second.
        $fields = array_diff($settings->getFillable(), [
            'header_background', 'powered_by',
        ]);
        // Compare editor values rather than whether another editor created the singleton.
        $attributes = $settings->only($fields);
        $attributes['show_how_platform_works'] = (bool) $settings->show_how_platform_works;
        ksort($attributes);

        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
    }
}
