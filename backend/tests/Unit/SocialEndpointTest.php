<?php

namespace Tests\Unit;

use App\Support\SocialEndpoint;
use PHPUnit\Framework\TestCase;

final class SocialEndpointTest extends TestCase
{
    public function test_endpoint_requires_plain_https_and_preserves_the_path(): void
    {
        self::assertSame(['host' => 'example.org', 'path' => '/api/v1'], SocialEndpoint::parse('https://example.org/api/v1'));
        foreach (['https://user@example.org/api/v1', 'https://example.org/api/v1?lang=ar', 'https://example.org/api/v1#section', 'http://example.org/api/v1'] as $url) {
            self::assertNull(SocialEndpoint::parse($url));
        }
    }
}
