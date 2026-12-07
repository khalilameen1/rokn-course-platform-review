<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\LearnerCourseApiTestCase;

final class LearnerFeedbackPrivacyTest extends LearnerCourseApiTestCase
{
    public function test_feedback_is_private_server_owned_and_belongs_to_the_signed_in_learner(): void
    {
        Storage::fake('feedback');
        $learner = $this->user();
        $this->withToken($learner->generateApiToken());
        $clientRequestId = (string) Str::uuid();
        DB::table('app_versions')->insert([
            'platform' => 'android',
            'distribution_channel' => 'direct',
            'version_name' => '1.0.22',
            'version_code' => 22,
            'is_force_update' => false,
            'is_active' => true,
            'download_url' => 'https://rokn.app/downloads/rokn-1.0.22.apk',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $headers = [
            'X-Rokn-Platform' => 'android',
            'X-Rokn-App-Version' => '1.0.22',
            'X-Rokn-App-Build' => '22',
        ];
        $response = $this->withHeaders($headers)->postJson('/api/v1/feedback', [
            'client_request_id' => $clientRequestId,
            'category' => 'suggestion',
            'message' => 'Please add a clearer explanation to this screen.',
            'screen_key' => 'settings.feedback',
            'platform' => 'android',
            'app_version' => 'forged-value',
            'build_number' => 99999,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'received');

        $publicId = $response->json('data.public_id');
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $conversation = $this->getJson('/api/v1/feedback/'.$publicId)->assertOk();
        self::assertTrue($conversation->headers->hasCacheControlDirective('no-store'));
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $publicId);
        $this->assertDatabaseHas('feedback_reports', [
            'public_id' => $publicId,
            'user_id' => $learner->id,
            'category' => 'suggestion',
            'app_version' => '1.0.22',
            'build_number' => 22,
        ]);
        $response->assertJsonMissingPath('data.access_token')->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.ip_hash');

        $this->withHeaders($headers)->postJson('/api/v1/feedback', [
            'client_request_id' => $clientRequestId,
            'category' => 'suggestion',
            'message' => 'Please add a clearer explanation to this screen.',
            'screen_key' => 'settings.feedback',
            'platform' => 'android',
            'app_version' => 'forged-value',
            'build_number' => 99999,
        ])->assertOk()
            ->assertJsonPath('data.public_id', $publicId)
            ->assertJsonPath('data.replayed', true);
        $this->assertDatabaseCount('feedback_reports', 1);
    }
}
