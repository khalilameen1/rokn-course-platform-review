<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\BunnyConfiguration;
use App\Http\Requests\Admin\Concerns\DoesNotFlashSecrets;
use Illuminate\Foundation\Http\FormRequest;

final class BunnyConnectionTestRequest extends FormRequest
{
    use DoesNotFlashSecrets;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'api_key' => 'nullable|string|max:'.BunnyConfiguration::SECRET_MAX_LENGTH,
            'library_id' => BunnyConfiguration::libraryIdRules(),
        ];
    }

    protected function sensitiveInputFields(): array
    {
        return ['bunny_api_key', 'bunny_storage_password', 'bunny_security_key', 'api_key'];
    }
}
