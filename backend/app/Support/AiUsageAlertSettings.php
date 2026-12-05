<?php

declare(strict_types=1);

namespace App\Support;

final class AiUsageAlertSettings
{
    public const FIELDS = [
        'ai_global_daily_request_limit' => ['label' => 'طلبات يومية', 'min' => 1, 'max' => 10000000],
        'ai_global_daily_token_budget' => ['label' => 'توكنز يومية', 'min' => 1000, 'max' => 1000000000],
        'ai_global_monthly_token_budget' => ['label' => 'توكنز شهرية', 'min' => 1000, 'max' => 10000000000],
    ];

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return array_map(static fn (array $field): array => [
            'sometimes', 'required', 'integer', 'min:'.$field['min'], 'max:'.$field['max'],
        ], self::FIELDS);
    }
}
