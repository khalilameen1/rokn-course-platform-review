<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\DesignSetting;

use App\Services\AppArtworkService;
use App\Support\ArtworkUpload;
use Illuminate\Foundation\Http\FormRequest;

final class DesignSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string|array<int, string>> */
    public function rules(): array
    {
        $rules = [
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['required', 'string', 'max:255'],
            'slogan_1_ar' => ['nullable', 'string', 'max:255'],
            'slogan_1_en' => ['nullable', 'string', 'max:255'],
            'slogan_2_ar' => ['nullable', 'string', 'max:255'],
            'slogan_2_en' => ['nullable', 'string', 'max:255'],
            'slogan_3_ar' => ['nullable', 'string', 'max:255'],
            'slogan_3_en' => ['nullable', 'string', 'max:255'],
            'color_1' => ['required', DesignSetting::COLOR_RULE],
            'color_2' => ['required', DesignSetting::COLOR_RULE],
            'color_3' => ['required', DesignSetting::COLOR_RULE],
            'color_4' => ['required', DesignSetting::COLOR_RULE],
            'logo_file' => ArtworkUpload::BrandMark->requestRules(),
            'icon_file' => ArtworkUpload::BrandMark->requestRules(),
            'home_background_file' => ArtworkUpload::HomeBackground->requestRules(),
            'show_how_platform_works' => ['nullable', 'boolean'],
            'how_platform_works_title_ar' => ['nullable', 'string', 'max:255'],
            'how_platform_works_title_en' => ['nullable', 'string', 'max:255'],
            'how_platform_works_video_link' => ['nullable', ...DesignSetting::INTRO_VIDEO_URL_RULES, 'max:'.DesignSetting::INTRO_VIDEO_URL_MAX_LENGTH],
            'editor_version' => ['required', 'string', 'size:64'],
            'authoring_request_id' => ['required', 'uuid'],
        ];
        foreach (array_keys(AppArtworkService::assets()) as $key) {
            $rules[$key.'_image_file'] = ArtworkUpload::RewardArtwork->requestRules();
        }

        return $rules;
    }
}
