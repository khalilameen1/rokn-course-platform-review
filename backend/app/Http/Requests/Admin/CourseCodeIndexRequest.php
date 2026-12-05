<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminCourseCodeReadService;

use Illuminate\Foundation\Http\FormRequest;

final class CourseCodeIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['nullable', 'string', 'max:'.AdminCourseCodeReadService::FILTER_CODE_LENGTH],
            'name' => ['nullable', 'string', 'max:'.AdminCourseCodeReadService::FILTER_NAME_LENGTH],
            'type' => ['nullable', 'string'],
            'course_id' => ['nullable', 'integer'],
            'lesson_id' => ['nullable', 'integer'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'string'],
        ];
    }
}
