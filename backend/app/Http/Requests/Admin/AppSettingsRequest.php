<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\DoesNotFlashSecrets;
use App\Models\CourseAccessPlan;
use App\Models\Setting;
use App\Services\BunnyConfiguration;
use App\Services\DeviceLoginService;
use App\Services\PackageChannelPricingService;
use App\Services\PublicAppSettingsService;
use App\Support\AiUsageAlertSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AppSettingsRequest extends FormRequest
{
    use DoesNotFlashSecrets;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'site_name_ar' => 'nullable|string|max:255',
            'site_name_en' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'direct_checkout_discount_percent' => 'required|numeric|min:0|max:'.PackageChannelPricingService::MAX_DIRECT_DISCOUNT,
            'seo_meta_title_ar' => 'nullable|string|max:255',
            'seo_meta_description_ar' => 'nullable|string|max:'.Setting::SEO_DESCRIPTION_MAX_LENGTH,
            'seo_meta_title_en' => 'nullable|string|max:255',
            'seo_meta_description_en' => 'nullable|string|max:'.Setting::SEO_DESCRIPTION_MAX_LENGTH,
            'english_translation' => 'nullable|boolean',
            'device_login_policy' => ['sometimes', 'required', Rule::in(array_keys(DeviceLoginService::POLICY_OPTIONS))],
            'bunny_enabled' => 'nullable|boolean',
            'bunny_api_key' => 'nullable|string|max:'.BunnyConfiguration::SECRET_MAX_LENGTH,
            'bunny_library_id' => BunnyConfiguration::libraryIdRules(),
            'bunny_cdn_hostname' => ['nullable', 'string', 'max:'.BunnyConfiguration::HOSTNAME_MAX_LENGTH, 'regex:'.BunnyConfiguration::HOSTNAME_PATTERN],
            'bunny_storage_zone_name' => 'nullable|string|max:255',
            'bunny_storage_password' => 'nullable|string|max:'.BunnyConfiguration::SECRET_MAX_LENGTH,
            'bunny_security_key' => 'nullable|string|max:'.BunnyConfiguration::SECRET_MAX_LENGTH,
            'support_whatsapp_url' => 'nullable|string|max:255',
            'facebook_url' => 'nullable|url|starts_with:https://|max:'.PublicAppSettingsService::SOCIAL_URL_MAX_LENGTH,
            'youtube_url' => 'nullable|url|starts_with:https://|max:'.PublicAppSettingsService::SOCIAL_URL_MAX_LENGTH,
            'instagram_url' => 'nullable|url|starts_with:https://|max:'.PublicAppSettingsService::SOCIAL_URL_MAX_LENGTH,
            'tiktok_url' => 'nullable|url|starts_with:https://|max:'.PublicAppSettingsService::SOCIAL_URL_MAX_LENGTH,
            'telegram_url' => 'nullable|url|starts_with:https://|max:'.PublicAppSettingsService::SOCIAL_URL_MAX_LENGTH,
            'whatsapp_url' => 'nullable|string|max:'.PublicAppSettingsService::SOCIAL_URL_MAX_LENGTH,
            ...AiUsageAlertSettings::rules(),
            'ai_plan_policy' => 'sometimes|required|array:'.implode(',', CourseAccessPlan::codes()),
            'ai_plan_policy.*.chat_enabled' => 'nullable|boolean',
            'ai_plan_policy.*.chat_message_limit' => 'required|integer|min:0|max:'
                .max(1, (int) config('course_plans.ai_tiers.mentor.chat_message_limit', 150)),
            'ai_plan_policy.*.chat_attachments_enabled' => 'nullable|boolean',
            'ai_plan_policy.*.project_feedback_level' => ['required', Rule::in(CourseAccessPlan::PROJECT_FEEDBACK_LEVELS)],
            'ai_plan_policy.*.project_followup_message_limit' => 'required|integer|min:0|max:'
                .max(1, (int) config('course_plans.ai_tiers.mentor.project_followup_message_limit', 50)),
            'editor_version' => 'required|string|size:64',
        ];
    }

    protected function sensitiveInputFields(): array
    {
        return ['bunny_api_key', 'bunny_storage_password', 'bunny_security_key', 'api_key'];
    }
}
