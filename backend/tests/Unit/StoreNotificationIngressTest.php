<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\StoreNotificationIngress;
use Illuminate\Http\Request as LaravelRequest;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class StoreNotificationIngressTest extends TestCase
{
    #[TestWith(['apple', 0, true])]
    #[TestWith(['google', 1, false])]
    public function test_the_stream_is_bounded_before_laravel_decodes_it(string $store, int $extra, bool $accepted): void
    {
        $body = json_encode(['note' => 'ok']).str_repeat(' ', StoreNotificationIngress::MAX_BYTES + $extra - 13);
        self::assertSame(StoreNotificationIngress::MAX_BYTES + $extra, strlen($body));
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $body);
        $request = Request::create('/api/store-notifications/'.$store, 'POST', [], [], [],
            ['CONTENT_TYPE' => 'application/json'], $stream);
        $response = StoreNotificationIngress::rejectOversized($request);
        if ($accepted) {
            self::assertNull($response);
            self::assertSame('ok', LaravelRequest::createFromBase($request)->input('note'));
        } else {
            self::assertSame(413, $response?->getStatusCode());
            self::assertSame(StoreNotificationIngress::MAX_BYTES + 1, ftell($stream));
        }
        fclose($stream);
    }

    public function test_a_large_declared_length_is_rejected_without_reading_and_other_routes_keep_their_own_limits(): void
    {
        $stream = fopen('php://temp', 'w+b');
        $headers = ['CONTENT_LENGTH' => StoreNotificationIngress::MAX_BYTES + 1];
        $create = fn ($path) => Request::create($path, 'POST', [], [], [], $headers, $stream);
        self::assertSame(413, StoreNotificationIngress::rejectOversized($create('/api/store-notifications/google'))?->getStatusCode());
        self::assertSame(0, ftell($stream));
        self::assertNull(StoreNotificationIngress::rejectOversized($create('/api/project-uploads')));
        fclose($stream);
    }
}
