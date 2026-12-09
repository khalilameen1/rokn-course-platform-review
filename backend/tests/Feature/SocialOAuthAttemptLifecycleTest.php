<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\SocialOAuthAttemptService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\Feature\API\ApiTestCase;

final class SocialOAuthAttemptLifecycleTest extends ApiTestCase
{
    public function test_callback_requires_an_unconsumed_unexpired_state_and_the_same_provider(): void
    {
        $this->travelTo(now()->startOfSecond());
        $service = app(SocialOAuthAttemptService::class);
        $state = Str::random(64);
        $attempt = $service->begin($state, 'google', 'rokn://auth', Str::random(43));

        self::assertSame($attempt->id, $service->inspectState($state)?->id);
        self::assertNull($service->consumeState($state, 'facebook'));
        self::assertNotNull($service->inspectState($state));
        self::assertSame($attempt->id, $service->consumeState($state, 'google')?->id);
        self::assertNull($service->inspectState($state));
        self::assertNull($service->consumeState($state, 'google'));
        self::assertNotNull($service->inspectKnownState($state, 'google'));

        $expiredState = Str::random(64);
        $expired = $service->begin($expiredState, 'google', 'rokn://auth', Str::random(43));
        $this->travelTo($expired->state_expires_at);
        self::assertNull($service->inspectState($expiredState));
        self::assertNull($service->consumeState($expiredState, 'google'));
        self::assertNotNull($service->inspectKnownState($expiredState, 'google'));
        self::assertNull($service->inspectKnownState($expiredState, 'facebook'));
    }

    public function test_completed_login_can_be_replayed_but_never_claimed_or_consumed_again(): void
    {
        $this->travelTo(now()->startOfSecond());
        $service = app(SocialOAuthAttemptService::class);
        $state = Str::random(64);
        $code = Str::random(64);
        $service->begin($state, 'google', 'rokn://auth', Str::random(43));
        $attempt = $service->consumeState($state, 'google');
        self::assertNotNull($attempt);
        $service->issueCompletion($attempt, $code, Crypt::encryptString('verified-credential'));
        $claim = $service->claimCompletion($code);
        self::assertNotNull($claim);
        self::assertTrue($service->finalizeCompletion($claim, Crypt::encryptString('session-receipt')));

        self::assertNotNull($service->inspectCompletion($code));
        self::assertNotNull($service->inspectCallbackReplay($state, 'google'));
        self::assertNull($service->claimCompletion($code));
        self::assertNull($service->consumeCompletion($code));
        self::assertNull($service->whileCompletionClaimIsOwned($claim->id, $claim->completion_claim_id, fn () => self::fail('Consumed login cannot issue another session')));
        self::assertFalse($service->finalizeCompletion($claim));

        $this->travelTo($attempt->completion_expires_at);
        self::assertNull($service->inspectCompletion($code));
        self::assertNull($service->inspectCallbackReplay($state, 'google'));
    }

    public function test_native_completion_expires_before_it_can_issue_a_session(): void
    {
        $this->travelTo(now()->startOfSecond());
        $service = app(SocialOAuthAttemptService::class);
        $native = $service->beginGoogleAndroid(Str::random(43));
        $claim = $service->claimCompletion($native['code']);
        self::assertNotNull($claim);
        $this->travelTo($claim->completion_expires_at);

        self::assertNull($service->inspectCompletion($native['code']));
        self::assertNull($service->claimCompletion($native['code']));
        self::assertNull($service->consumeCompletion($native['code']));
        self::assertNull($service->whileCompletionClaimIsOwned($claim->id, $claim->completion_claim_id, fn () => self::fail('Expired login cannot issue a session')));
    }

    public function test_stale_claim_cannot_release_or_finalize_its_replacement(): void
    {
        $this->travelTo(now()->startOfSecond());
        $service = app(SocialOAuthAttemptService::class);
        $native = $service->beginGoogleAndroid(Str::random(43));
        $first = $service->claimCompletion($native['code']);
        self::assertNotNull($first);
        self::assertNull($service->claimCompletion($native['code']));
        $this->travel(2)->minutes();
        $replacement = $service->claimCompletion($native['code']);
        self::assertNotNull($replacement);
        self::assertNotSame($first->completion_claim_id, $replacement->completion_claim_id);

        $service->releaseCompletion($first);
        self::assertSame($replacement->completion_claim_id, $replacement->fresh()->completion_claim_id);
        self::assertFalse($service->finalizeCompletion($first));
        self::assertSame('issued', $service->whileCompletionClaimIsOwned($replacement->id, $replacement->completion_claim_id, fn () => 'issued'));
        self::assertTrue($service->finalizeCompletion($replacement));
    }

    public function test_session_issued_before_expiry_can_still_finalize_after_the_deadline(): void
    {
        $this->travelTo(now()->startOfSecond());
        $service = app(SocialOAuthAttemptService::class);
        $native = $service->beginGoogleAndroid(Str::random(43));
        $claim = $service->claimCompletion($native['code']);
        self::assertNotNull($claim);
        $this->travelTo($claim->completion_expires_at->copy()->subSecond());
        self::assertSame('issued', $service->whileCompletionClaimIsOwned($claim->id, $claim->completion_claim_id, fn () => 'issued'));
        $this->travel(2)->seconds();

        self::assertTrue($service->finalizeCompletion($claim, Crypt::encryptString('delivered-session')));
        self::assertNotNull($claim->fresh()->completion_consumed_at);
        self::assertNull($service->inspectCompletion($native['code']));
    }
}
