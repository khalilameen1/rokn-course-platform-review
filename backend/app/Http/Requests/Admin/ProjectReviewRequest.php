<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\ProjectReviewFeedback;
use Illuminate\Foundation\Http\FormRequest;

final class ProjectReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['feedback' => ProjectReviewFeedback::rules(! $this->routeIs('admin.project-submissions.reject'))];
    }
}
