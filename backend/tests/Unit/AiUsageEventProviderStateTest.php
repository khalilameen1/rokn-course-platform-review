<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\AiUsageEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AiUsageEventProviderStateTest extends TestCase
{
    public static function providerStates(): array
    {
        return [
            'not sent' => [null, false],
            'running' => ['started', true],
            'unknown' => ['outcome_unknown', true],
            'safe retry' => ['retry_safe', false],
            'landed' => ['landed', false],
            'settled' => ['settled', false],
        ];
    }

    #[DataProvider('providerStates')]
    public function test_provider_outcome_is_independent_of_reservation_status(?string $state, bool $pending): void
    {
        $event = new AiUsageEvent;
        $event->metadata = ['provider_call_state' => $state];
        foreach (['reserved', 'completed', 'cancelled'] as $status) {
            $event->status = $status;
            self::assertSame($pending, $event->hasPendingProviderOutcome());
        }
    }
}
