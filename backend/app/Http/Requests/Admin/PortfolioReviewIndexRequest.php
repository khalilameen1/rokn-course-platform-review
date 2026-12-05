<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

use App\Services\AdminPortfolioReviewReadService;

use Illuminate\Foundation\Http\FormRequest;

final class PortfolioReviewIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['status' => ['nullable', Rule::in(array_keys(AdminPortfolioReviewReadService::statuses()))]];
    }
}
