<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Admin\ProductAnalyticsController;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseAuthoringRevision;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\AdminContentInventoryReadService;
use App\Services\AdminNotificationCampaignReadService;
use App\Services\AdminProductAnalyticsReadService;
use App\Services\ProductEventService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminProductAnalyticsReadServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_composition_does_not_resolve_a_controller_or_write_data(): void
    {
        $this->app->bind(ProductAnalyticsController::class, static function (): never {
            throw new \LogicException('Analytics reading cannot resolve a controller.');
        });
        Http::preventStrayRequests();
        Bus::fake();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $report = app(AdminProductAnalyticsReadService::class)->report(periodKey: '7d', includeFinance: true);
        $writes = array_filter(DB::getQueryLog(), static fn (array $query): bool => preg_match('/^\s*(insert|update|delete|replace|create|alter|drop)\b/i', $query['query']) === 1);
        DB::disableQueryLog();
        self::assertSame([], $writes);
        self::assertSame('7d', $report['period']->key);
        self::assertNotNull($report['paymentChannelReport']);
        self::assertNotNull($report['invoiceReport']);
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_course_report_keeps_canonical_archived_identity_and_excludes_platform_cash(): void
    {
        $canonical = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس أصلي', 'is_coming_soon' => true]);
        $revision = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'نسخة تحرير', 'is_coming_soon' => true]);
        CourseAuthoringRevision::query()->create(['canonical_course_id' => $canonical->id, 'revision_course_id' => $revision->id,
            'base_authoring_version' => 1, 'status' => CourseAuthoringRevision::DRAFT, 'active_slot' => 'course:'.$canonical->id, 'clone_key' => (string) Str::uuid()]);
        $canonical->delete();
        $reports = app(AdminProductAnalyticsReadService::class);
        $report = $reports->report((int) $revision->id, 'all', includeFinance: true);
        self::assertSame((int) $canonical->id, $report['filters']['course_id']);
        self::assertSame([$canonical->id => 'كورس أصلي'], $reports->courseOptions());
        self::assertSame([], $reports->courseOptions('نسخة تحرير'));
        self::assertNull($report['paymentChannelReport']);
        self::assertNull($report['invoiceReport']);
        self::assertSame('unavailable', $report['paymentChanges']['gross']['status']);
    }

    public function test_an_archived_bookmark_reads_the_original_course_events_and_label_after_deletion(): void
    {
        $canonical = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'Original', 'is_coming_soon' => true]);
        $archive = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'Archive', 'is_coming_soon' => true]);
        CourseAuthoringRevision::query()->create([
            'canonical_course_id' => $canonical->id, 'revision_course_id' => $archive->id,
            'base_authoring_version' => 1, 'published_authoring_version' => 2,
            'status' => CourseAuthoringRevision::ARCHIVED, 'clone_key' => (string) Str::uuid(),
        ]);
        app(ProductEventService::class)->record([
            'event_id' => (string) Str::uuid(), 'session_key' => (string) Str::uuid(),
            'event_name' => 'course_opened', 'source' => 'app', 'course_id' => $canonical->id,
            'occurred_at' => now()->toIso8601String(),
        ]);
        $canonical->delete();
        $reports = app(AdminProductAnalyticsReadService::class);
        $report = $reports->report((int) $archive->id, 'all');
        self::assertSame($canonical->id, $report['filters']['course_id']);
        self::assertSame('Original', $reports->courseLabel($report['filters']['course_id']));
        self::assertSame(1, collect($report['analytics']['activity'])->firstWhere('event', 'course_opened')['total']);
        self::assertNull($reports->canonicalCourseId(null));
    }

    public function test_shared_name_matching_preserves_each_screens_course_scope(): void
    {
        $published = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'خصم _50%!', 'is_coming_soon' => false]);
        $english = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'تصميم', 'name_en' => 'Guide_50%!', 'is_coming_soon' => false]);
        $draft = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'مسودة _50%!', 'is_coming_soon' => true]);
        $deleted = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'محذوف _50%!', 'is_coming_soon' => false]);
        $deleted->delete();
        Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'خصم X500', 'is_coming_soon' => false]);

        $inventory = app(AdminContentInventoryReadService::class);
        $reports = app(AdminProductAnalyticsReadService::class);
        $campaigns = app(AdminNotificationCampaignReadService::class);
        self::assertEqualsCanonicalizing([$published->id, $english->id, $draft->id], array_keys($inventory->searchCourseOptions('_50%!')));
        self::assertEqualsCanonicalizing([$published->id, $english->id, $draft->id, $deleted->id], array_keys($reports->courseOptions('_50%!')));
        self::assertEqualsCanonicalizing([$published->id, $english->id], array_keys($campaigns->courseOptions('_50%!')));
        self::assertSame([$published->id => $published->name_ar], $campaigns->courseOptions((string) $published->id));
        self::assertSame([], $campaigns->courseOptions((string) $draft->id));
        self::assertSame([], $campaigns->courseOptions((string) $deleted->id));
    }

    public function test_issuance_history_survives_artifact_erasure_without_counting_pending_credentials(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $course = Course::query()->forceCreate(['tenant_id' => 1, 'name_ar' => 'كورس الشهادة', 'is_coming_soon' => false]);
        $certificate = static function (string $email, string $path, bool $checked) use ($course): Certificate {
            $user = User::query()->forceCreate([
                'name' => 'Learner', 'email' => $email, 'role' => 'client', 'active' => true,
            ]);

            return Certificate::query()->create([
                'public_id' => (string) Str::uuid(), 'user_id' => $user->id, 'course_id' => $course->id,
                'image_path' => $path, 'generated_at' => now()->subDay(), 'status' => 'active',
                'artifact_checked_at' => $checked ? now() : null,
            ]);
        };
        $issued = $certificate('issued@example.test', 'certificates/issued.png', true);
        $certificate('legacy@example.test', 'certificates/legacy.png', false);
        $certificate('waiting@example.test', 'pending', false);

        $reports = app(AdminProductAnalyticsReadService::class);
        $issuances = static fn (): array => collect($reports->report($course->id, 'all')['analytics']['activity'])
            ->firstWhere('event', 'certificate_issued');
        $before = $issuances();
        self::assertSame(2, $before['total']);
        self::assertSame(2, $before['unique_actors']);

        app(AccountDeletionService::class)->delete($issued->user);

        $erased = $issued->fresh();
        self::assertTrue($erased->isRevokedCredential());
        self::assertFalse($erased->hasRecordedArtifact());
        self::assertNotNull($erased->artifact_checked_at);
        self::assertSame($before, $issuances());
    }
}
