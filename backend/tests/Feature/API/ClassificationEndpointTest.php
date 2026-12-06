<?php

declare(strict_types=1);

namespace Tests\Feature\API;

/**
 * Feature tests covering classifications and user interest selections.
 */
class ClassificationEndpointTest extends ApiTestCase
{
    public function test_can_list_classifications(): void
    {
        $this->getJson('/api/v1/classifications')->assertOk()
            ->assertJsonPath('data.0.id', 1)
            ->assertJsonPath('data.0.name_ar', 'برمجة');
    }

    public function test_authenticated_user_can_update_interests(): void
    {
        $this->actingAs($this->user, 'api')->postJson('/api/v1/user/interests', [
            'classification_ids' => [1],
        ])->assertOk();

        $this->postJson('/api/v1/user/interests', ['classification_ids' => [1, 2]])->assertUnprocessable();
        $this->assertDatabaseHas('classification_user', ['user_id' => $this->user->id, 'classification_id' => 1]);
        $this->assertDatabaseMissing('classification_user', ['user_id' => $this->user->id, 'classification_id' => 2]);
    }
}
