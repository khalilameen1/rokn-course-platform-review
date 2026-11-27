<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\LearningPlatformTestCase;

final class SocialLoginCompletionTest extends LearningPlatformTestCase
{
    public function test_social_completion_rejects_untrusted_provider_and_consumes_code_once(): void
    {
        $code = str_repeat('a', 64);
        $verifier = str_repeat('v', 64);
        $challenge = rtrim(strtr(
            base64_encode(hash('sha256', $verifier, true)),
            '+/',
            '-_'
        ), '=');
        DB::table('social_oauth_attempts')->insert([
            'state_hash' => hash('sha256', 'state-'.$code),
            'completion_hash' => hash('sha256', $code),
            'provider' => 'untrusted-provider',
            'encrypted_token' => Crypt::encryptString('provider-token'),
            'code_challenge' => $challenge,
            'return_to' => 'rokn://auth',
            'state_expires_at' => now()->addMinute(),
            'completion_expires_at' => now()->addMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/social-auth/complete', [
            'code' => $code,
            'code_verifier' => $verifier,
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 'social_login_expired');
        self::assertNotNull(DB::table('social_oauth_attempts')
            ->where('completion_hash', hash('sha256', $code))
            ->value('completion_consumed_at'));
    }
}
