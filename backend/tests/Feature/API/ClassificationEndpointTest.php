<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Models\Classification;
use App\Services\CourseCatalogueRevisionService;
use Illuminate\Support\Facades\DB;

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

    public function test_classifications_reply_belongs_to_the_current_revision_after_publication_interrupts_the_read(): void
    {
        $revisions = app(CourseCatalogueRevisionService::class);
        $before = $revisions->current();
        $published = false;
        DB::connection()->beforeExecuting(static function (string $query) use (&$published): void {
            if ($published || str_contains($query, 'from "classifications"') === false) {
                return;
            }

            $published = true;
            Classification::query()->findOrFail(1)->update(['name_ar' => 'تصنيف منشور']);
        });

        $response = $this->getJson('/api/v1/classifications')->assertOk();
        self::assertTrue($published);
        $after = $revisions->current();
        self::assertGreaterThan($before, $after);
        $response->assertJsonPath('data.0.name_ar', 'تصنيف منشور')
            ->assertJsonPath('catalogue_revision', $after);
    }

    public function test_classifications_require_a_retry_when_publication_changes_both_reads(): void
    {
        $revisions = app(CourseCatalogueRevisionService::class);
        $publications = 0;
        DB::connection()->beforeExecuting(static function (string $query) use ($revisions, &$publications): void {
            if (str_contains($query, 'from "classifications"')) {
                $publications++;
                DB::table('classifications')->where('id', 1)->update(['name_ar' => 'تصنيف '.$publications]);
                $revisions->invalidateAfterCommit();
            }
        });

        $response = $this->getJson('/api/v1/classifications')->assertConflict()
            ->assertJsonPath('code', 'catalogue_changed')
            ->assertJsonMissingPath('data.0');
        self::assertSame(2, $publications);
        $response->assertJsonPath('data.catalogue_revision', $revisions->current());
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
