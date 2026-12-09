<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

final class ClientEventTiming
{
    /** @return list<string> */
    public static function validationRules(): array
    {
        return ['required', 'date', 'after_or_equal:-'.config('learner_contracts.client_event_timing.max_age_days').' days'];
    }

    public static function occurredAt(string $value, CarbonImmutable $receivedAt): CarbonImmutable
    {
        $occurredAt = CarbonImmutable::parse($value)->utc();

        return $occurredAt->between(
            $receivedAt->subDays((int) config('learner_contracts.client_event_timing.max_age_days')),
            $receivedAt->addSeconds((int) config('learner_contracts.client_event_timing.max_future_skew_seconds')),
            true
        ) ? $occurredAt : $receivedAt;
    }
}
