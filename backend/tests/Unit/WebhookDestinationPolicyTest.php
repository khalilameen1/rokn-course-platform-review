<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\WebhookDestinationPolicy;
use PHPUnit\Framework\TestCase;

final class WebhookDestinationPolicyTest extends TestCase
{
    public function test_only_public_destinations_are_eligible_for_delivery(): void
    {
        $policy = new WebhookDestinationPolicy;
        foreach (['::c000:0201', '::192.0.2.1', '192.0.2.1', '::1', 'invalid'] as $reserved) {
            self::assertFalse($policy->isPublicAddress($reserved));
        }
        self::assertTrue($policy->isPublicAddress('2606:4700:4700::1111'));
        self::assertSame('1.1.1.1', $policy->resolve('https://1.1.1.1/events')['address']);
    }
}
