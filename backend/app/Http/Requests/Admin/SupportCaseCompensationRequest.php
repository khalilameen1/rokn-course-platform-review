<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\CourseCompensationInput;
use Illuminate\Foundation\Http\FormRequest;

final class SupportCaseCompensationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['version' => 'required|integer|min:1'] + CourseCompensationInput::rules();
    }
}
