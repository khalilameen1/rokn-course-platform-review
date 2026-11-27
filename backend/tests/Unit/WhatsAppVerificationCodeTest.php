<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\WhatsAppService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WhatsAppVerificationCodeTest extends TestCase
{
    public function test_provider_receives_one_json_post_per_attempt(): void
    {
        config()->set('whatsapp.whatspie', ['api_url' => 'https://provider.test/messages', 'api_key' => 'fixture', 'device' => 'test-phone']);
        Http::fake(['provider.test/*' => Http::sequence()->pushStatus(202)->pushStatus(503)]);
        $service = new WhatsAppService;
        self::assertTrue($service->sendTextMessage('+298 211234', 'رسالة'));
        self::assertFalse($service->sendTextMessage('+298 211234', 'رسالة'));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer fixture')
            && $request['receiver'] === '298211234' && $request['params']['text'] === 'رسالة');
    }

    public function test_verification_codes_are_numeric_configured_length_and_random(): void
    {
        config()->set('whatsapp.verification.code_length', 6);

        $codes = collect(range(1, 20))
            ->map(static fn (): string => WhatsAppService::generateCode());

        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^\d{6}$/', $code);
        }

        self::assertGreaterThan(1, $codes->unique()->count());
    }
}
