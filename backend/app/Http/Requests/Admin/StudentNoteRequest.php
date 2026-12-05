<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\UserNote;

use Illuminate\Foundation\Http\FormRequest;

final class StudentNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'note' => 'required|string|max:'.UserNote::MAX_LENGTH,
            'authoring_request_id' => 'required|uuid',
        ];
    }
}
