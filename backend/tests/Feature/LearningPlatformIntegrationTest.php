<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Services\LearningEvidenceService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\LearningPlatformTestCase;

final class LearningPlatformIntegrationTest extends LearningPlatformTestCase
{
    public function test_client_duration_cannot_create_or_lower_the_completion_threshold(): void
    {
        $lesson = new Lesson(['duration_minutes' => null]);
        config()->set('learning_evidence.minimum_verified_seconds', 20);
        config()->set('learning_evidence.required_fraction', 0.80);

        $service = app(LearningEvidenceService::class);
        self::assertNull($service->requiredSeconds($lesson, 1));

        $lesson->duration_minutes = 1;
        $mediaState = new LessonMediaState([
            'duration_seconds' => 60,
        ]);
        $mediaState->exists = true;
        $lesson->setRelation('mediaState', $mediaState);
        self::assertSame(48, $service->requiredSeconds($lesson, 1));
        self::assertSame(48, $service->requiredSeconds($lesson, 3600));
    }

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
