<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseCodeResource;
use App\Filament\Resources\CourseCodeResource\Pages\CreateCourseCode;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\Course;
use App\Models\CourseCode;
use App\Models\User;
use App\Services\CourseStagedAuthoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\ProductionCourseCodeSchema;
use Tests\TestCase;

/**
 * The service-level boundary (receipt inside the creation transaction, full
 * rollback on a failed receipt) is proven in
 * AdminCourseCodeManagementTest::test_creation_completes_one_receipt_in_the_same_transaction
 * and ::test_receipt_failure_rolls_back_every_code_and_allows_a_clean_retry.
 * These tests prove the dashboard create page goes through that boundary.
 */
final class AdminTransactionBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ProductionCourseCodeSchema::applySqliteBridge();
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->withoutMiddleware(RequireAdminMfa::class);
    }

    public function test_one_code_creation_completes_one_receipt(): void
    {
        $admin = $this->admin();
        $course = $this->course();
        $payload = $this->payload($course->id);

        $this->actingAs($admin, 'web');
        $page = Livewire::test(CreateCourseCode::class)->fillForm($payload);
        $intent = $page->get('creationIntent');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $page->call('create')->assertHasNoFormErrors();
            self::assertSame(1, CourseCode::query()->count(), 'A replayed receipt must not create another code.');
        }

        $code = CourseCode::query()->where('course_id', $course->id)->where('name', 'كود المنحة')->sole();
        $receipt = DB::table('admin_authoring_create_intents')
            ->where('actor_id', $admin->id)
            ->where('route_name', CourseCodeResource::draftOperation())
            ->where('intent_id', $intent)
            ->sole();
        self::assertSame('completed', $receipt->status);
        self::assertSame(CourseCode::class, $receipt->resource_type);
        self::assertSame((int) $code->id, (int) $receipt->resource_id);
    }

    public function test_rejected_target_writes_no_code_and_no_completed_receipt(): void
    {
        $admin = $this->admin();
        // A draft copy passes the request's exists rule; only the service's
        // in-transaction target check rejects it.
        $draft = app(CourseStagedAuthoringService::class)->draftFor($this->course());
        $payload = $this->payload($draft->id);

        $this->actingAs($admin, 'web');
        $page = Livewire::test(CreateCourseCode::class)->fillForm($payload);
        $intent = $page->get('creationIntent');
        $page->call('create')->assertHasFormErrors(['course_id']);

        self::assertSame(0, CourseCode::query()->count());
        self::assertFalse(DB::table('admin_authoring_create_intents')
            ->where('intent_id', $intent)
            ->where('status', 'completed')
            ->exists());
    }

    /** @return array<string, mixed> */
    private function payload(int $courseId): array
    {
        return [
            'name' => 'كود المنحة',
            'type' => 'course',
            'max_uses' => 50,
            'course_id' => $courseId,
        ];
    }

    private function admin(): User
    {
        return User::query()->forceCreate([
            'name' => 'Code Admin', 'email' => 'course-grant-admin@rokn.test',
            'role' => 'admin', 'active' => true,
        ]);
    }

    private function course(): Course
    {
        return Course::query()->forceCreate([
            'tenant_id' => 1, 'name_ar' => 'كورس الأكواد', 'price' => 100,
            'is_coming_soon' => false, 'is_catalog_visible' => true,
            'authoring_version' => 1, 'last_published_authoring_version' => 1, 'published_at' => now(),
        ]);
    }
}
