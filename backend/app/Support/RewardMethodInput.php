<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CoinEarningMethod;

/** Shared input boundary for validated task forms; the owner receives UTC instants. */
final class RewardMethodInput
{
    public static function fromLocalForm(array $data): array
    {
        unset($data['authoring_request_id'], $data['editor_version']);
        foreach ($data as $field => $value) {
            $data[$field] = match ($field) {
                'title_ar', 'title_en' => trim((string) $value),
                'action_key', 'campaign_key', 'action_url' => filled($value) ? trim((string) $value) : null,
                'starts_at', 'ends_at' => BusinessClock::localInputToUtc($value),
                'coins_amount', 'verification_delay_seconds' => (int) $value,
                'total_claim_limit' => filled($value) ? (int) $value : null,
                'sort_order' => (int) ($value ?? CoinEarningMethod::AUTHORING_DEFAULTS['sort_order']),
                'requires_external_visit', 'is_active' => (bool) $value,
                default => $value,
            };
        }

        return $data;
    }
}
