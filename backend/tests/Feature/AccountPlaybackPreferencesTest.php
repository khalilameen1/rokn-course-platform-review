<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\LearnerCourseApiTestCase;

final class AccountPlaybackPreferencesTest extends LearnerCourseApiTestCase
{
    public function test_only_real_playback_preferences_are_account_scoped_and_returned_by_profile(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'api')->putJson('/api/v1/user/profile', [
            'video_quality_preference' => '720p',
            'playback_speed' => 1.5,
        ])->assertOk()
            ->assertJsonPath('data.video_quality_preference', '720p')
            ->assertJsonPath('data.playback_speed', 1.5)
            ->assertJsonMissingPath('data.autoplay_next_enabled')
            ->assertJsonMissingPath('data.video_fit_mode');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'video_quality_preference' => '720p',
        ]);
    }

    public function test_retired_playback_switches_cannot_create_hidden_account_settings(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'api')->putJson('/api/v1/user/profile', [
            'autoplay_next_enabled' => false,
            'video_fit_mode' => 'contain',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'autoplay_next_enabled',
                'video_fit_mode',
            ]);
    }
}
