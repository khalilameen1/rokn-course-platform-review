<?php

declare(strict_types=1);

namespace App\Services;

use App\Settings\SocialProfileSettings;
use App\Settings\SiteSettings;
use App\Models\Setting;
use Illuminate\Support\Arr;

final class AdminAppSettingsReadService
{
    /** @return array{settings: Setting, preferences: array<string, string|bool|null>} */
    public function snapshot(): array
    {
        return ['settings' => Setting::query()->firstOrNew([]), 'preferences' => (new SocialProfileSettings)->toArray() + (new SiteSettings)->toArray()];
    }

    public function defaultAiPolicy(): array
    {
        $fields = ['chat_enabled', 'chat_message_limit', 'chat_attachments_enabled',
            'project_feedback_level', 'project_followup_message_limit'];

        return collect(app(CoursePlanDefinitionService::class)->defaults(0))
            ->mapWithKeys(fn (array $plan): array => [$plan['code'] => Arr::only($plan, $fields)])
            ->all();
    }
}
