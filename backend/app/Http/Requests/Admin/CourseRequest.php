<?php

namespace App\Http\Requests\Admin;

use App\Models\CourseAccessPlan;
use App\Support\CourseBadge;

use App\Auth\AdminPermissionMatrix;
use App\Data\CourseAuthoringEdit;
use App\Models\Course;
use App\Services\CertificateTextTemplateService;
use App\Support\UnicodeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CourseRequest extends FormRequest
{
    public const NAME_MAX_LENGTH = 255;

    public const DESCRIPTION_MAX_LENGTH = 6000;

    public const ATTACHMENT_TITLE_MAX_LENGTH = 120;

    public const ATTACHMENT_BODY_MAX_LENGTH = 500;

    public const ATTACHMENT_BUTTON_MAX_LENGTH = 80;

    public const CATALOG_BADGE_MAX_LENGTH = 40;

    public const SEARCH_KEYWORDS_MAX_LENGTH = 2000;

    private const EDITABLE_PLAN_FIELDS = [
        'price_egp',
        'is_active',
        'certificate_enabled',
        'delivery_cost_usd',
    ];

    protected function prepareForValidation(): void
    {
        $singleLine = [
            'name_ar', 'name_en', 'attachment_prompt_title',
            'attachment_prompt_button_text', 'catalog_badge_ar',
            'catalog_badge_en', 'search_keywords_ar', 'search_keywords_en',
        ];
        $multiline = ['description_ar', 'description_en', 'attachment_prompt_body'];
        $normalized = [];
        foreach ($singleLine as $field) {
            if ($this->has($field)) {
                $normalized[$field] = UnicodeText::clean($this->input($field), false);
            }
        }
        foreach ($multiline as $field) {
            if ($this->has($field)) {
                $normalized[$field] = UnicodeText::clean($this->input($field));
            }
        }
        $plans = $this->input('access_plans');
        if (is_array($plans)) {
            foreach (CourseAccessPlan::codes() as $code) {
                if (! is_array($plans[$code] ?? null)) {
                    continue;
                }
                // Runtime AI policy is neither displayed nor owned here. Drop
                // stale or crafted fields before validation; the plan service
                // reloads its authoritative runtime values under the DB lock.
                $plans[$code] = array_intersect_key(
                    $plans[$code],
                    array_flip(self::EDITABLE_PLAN_FIELDS)
                );
                // Cost approval is an administrator operation. Moderators may
                // edit content/offers but cannot declare their delivery free.
                if (! app(AdminPermissionMatrix::class)->isAdministrator($this->user())) {
                    unset($plans[$code]['delivery_cost_usd']);
                }
            }
            $normalized['access_plans'] = $plans;
        }
        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /** @return bool */
    public function authorize()
    {
        return true;
    }

    /** @return array */
    public function rules()
    {
        $certificateTemplateKeys = app(CertificateTextTemplateService::class)->keys();
        $updating = $this->isMethod('patch') || $this->isMethod('put');

        $promptEnabled = $this->boolean('attachment_prompt_enabled');
        $requiredPromptOptions = $promptEnabled
            && (! $this->filled('attachment_prompt_at_seconds') || ! $this->filled('attachment_prompt_frequency'))
            && ($course = $this->route('course')) instanceof Course && $course->activePdfs()->exists();
        $promptOptionRule = fn (string $key) => $requiredPromptOptions
            ? 'required'
            : Rule::excludeIf(! $this->filled($key));

        return [
            'name_ar' => $updating
                ? ['sometimes', 'required', 'string', 'min:3', 'max:'.self::NAME_MAX_LENGTH]
                : ['required', 'string', 'min:3', 'max:'.self::NAME_MAX_LENGTH],
            'authoring_version' => [$updating ? 'required' : 'nullable', 'integer', 'min:1'],
            'authoring_request_id' => [$this->isMethod('post') ? 'required' : 'nullable', 'uuid'],
            'name_en' => 'nullable|string|max:'.self::NAME_MAX_LENGTH,
            'description_ar' => 'nullable|string|max:'.self::DESCRIPTION_MAX_LENGTH,
            'description_en' => 'nullable|string|max:'.self::DESCRIPTION_MAX_LENGTH,
            'image' => [
                'nullable', 'image', 'mimes:'.implode(',', array_keys(config('course_attachments.cover_formats'))),
                'max:'.config('course_attachments.cover_max_kilobytes'),
                Rule::dimensions(config('course_attachments.cover_dimensions')),
            ],
            'grant_chat_attachments_to_current_enrollments' => 'nullable|boolean',
            'grant_project_followup_attachments_to_current_enrollments' => 'nullable|boolean',
            'attachment_prompt_enabled' => 'nullable|boolean',
            'attachment_prompt_at_seconds' => [$promptOptionRule('attachment_prompt_at_seconds'), 'integer', 'min:0', 'max:3600'],
            'attachment_prompt_frequency' => [
                $promptOptionRule('attachment_prompt_frequency'),
                Rule::in(array_keys((array) config('course_attachments.prompt.frequencies', []))),
            ],
            'attachment_prompt_title' => 'nullable|string|max:'.self::ATTACHMENT_TITLE_MAX_LENGTH,
            'attachment_prompt_body' => 'nullable|string|max:'.self::ATTACHMENT_BODY_MAX_LENGTH,
            'attachment_prompt_button_text' => 'nullable|string|max:'.self::ATTACHMENT_BUTTON_MAX_LENGTH,
            'path_id' => 'nullable|exists:paths,id',
            'publishing_intent' => ['nullable', Rule::in(['save', 'publish'])],
            'is_catalog_visible' => 'nullable|boolean',
            'is_main_course' => 'nullable|boolean',
            // Older dashboard/API callers may omit this newly introduced field;
            // the database has a safe default of 100.  When it is supplied it
            // must still be a concrete, bounded integer (never null).
            'home_sort_order' => 'sometimes|required|integer|min:0|max:10000',
            'catalog_badge_ar' => 'nullable|string|max:'.self::CATALOG_BADGE_MAX_LENGTH,
            'catalog_badge_en' => 'nullable|string|max:'.self::CATALOG_BADGE_MAX_LENGTH,
            'catalog_badge_tone' => ['nullable', Rule::in(array_keys(CourseBadge::TONES))],
            'search_keywords_ar' => 'nullable|string|max:'.self::SEARCH_KEYWORDS_MAX_LENGTH,
            'search_keywords_en' => 'nullable|string|max:'.self::SEARCH_KEYWORDS_MAX_LENGTH,
            'level_id' => 'nullable|required_if:awards_badge,1|exists:levels,id',
            'awards_badge' => 'nullable|boolean',
            'badge_track' => ['nullable', 'required_if:awards_badge,1', Rule::in(array_keys(Course::BADGE_TRACKS))],
            'certificate_text_template_key' => $updating
                ? ['sometimes', 'required', Rule::in($certificateTemplateKeys)]
                : ['required', Rule::in($certificateTemplateKeys)],
            'classification_ids' => 'nullable|array|max:12',
            'classification_ids.*' => 'integer|distinct|exists:classifications,id',
            'classification_ids_present' => 'nullable|boolean',
            'teacher_ids' => 'nullable|array|max:10',
            'teacher_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('users', 'id')->where(fn ($query) => $query->whereIn('role', ['teacher', 'admin'])),
            ],
            'teacher_ids_present' => 'nullable|boolean',
            'access_plans' => 'nullable|array:'.implode(',', CourseAccessPlan::codes()),
            'access_plans.basic' => 'required_with:access_plans|array',
            'access_plans.guided' => 'required_with:access_plans|array',
            'access_plans.mentor' => 'required_with:access_plans|array',
            'access_plans.*' => 'array:'.implode(',', self::EDITABLE_PLAN_FIELDS),
            'access_plans.*.price_egp' => 'sometimes|nullable|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'access_plans.*.is_active' => 'nullable|boolean',
            'access_plans.*.certificate_enabled' => 'nullable|boolean',
            'access_plans.*.delivery_cost_usd' => 'nullable|numeric|min:0|max:999999.999999',
        ];
    }

    public function authoringEdit(): CourseAuthoringEdit
    {
        return CourseAuthoringEdit::fromValidated($this->validated());
    }
}
