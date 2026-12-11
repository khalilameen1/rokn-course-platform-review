<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseCodeResource\Pages\CreateCourseCode;
use App\Filament\Resources\CourseCodeResource\Pages\EditCourseCode;
use App\Models\Course;
use App\Models\CourseCode;
use App\Models\CourseEnrollment;
use App\Models\CoursePdf;
use App\Models\Lesson;
use App\Models\User;
use App\Services\CoursePublishingService;
use App\Services\CourseStagedAuthoringService;
use App\Support\CourseCodeRejection;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ProductionCourseCodeSchema;
use Tests\TestCase;

final class CourseAttachmentLearnerLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private CoursePdf $original;

    private CourseStagedAuthoringService $revisions;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'course_pdfs.disk' => 'learner-attachments',
            'filesystems.disks.learner-attachments' => [
                'driver' => 'local', 'root' => storage_path('app/learner-attachments'),
                'visibility' => 'private',
            ],
        ]);
        Storage::fake('learner-attachments');
        // Publication readiness is covered separately. Clone, publish, lineage,
        // entitlement and the signed HTTP routes remain real here.
        $publishing = Mockery::mock(CoursePublishingService::class);
        $publishing->shouldReceive('audit')->andReturn(['ready' => true, 'issues' => []]);
        $this->revisions = $this->app->makeWith(CourseStagedAuthoringService::class, ['publishing' => $publishing]);
        $this->course = (new Course)->forceFill([
            'tenant_id' => 1, 'name_ar' => 'كورس الملفات', 'description_ar' => 'وصف',
            'price' => 0, 'is_coming_soon' => false, 'is_catalog_visible' => true,
            'authoring_version' => 4, 'last_published_authoring_version' => 4,
            'published_at' => now(),
        ]);
        $this->course->save();
        $module = $this->course->modules()->create(['title_ar' => 'الوحدة', 'order' => 1]);
        $lesson = Lesson::create(['list_id' => $this->course->id, 'title_ar' => 'درس']);
        $this->course->sections()->create([
            'module_id' => $module->id,
            'section_type' => 'lesson', 'sectionable_type' => Lesson::class,
            'sectionable_id' => $lesson->id, 'order' => 1,
        ]);
        $user = (new User)->forceFill([
            'name_ar' => 'متعلم', 'email' => 'learner-files@example.test',
            'role' => 'client', 'active' => true,
        ]);
        $user->save();
        (new CourseEnrollment)->forceFill([
            'tenant_id' => 1,
            'course_id' => $this->course->id, 'user_id' => $user->id,
            'is_active' => true, 'expires_at' => now()->addDay(),
        ])->save();
        $this->withToken($user->generateApiToken());
        Storage::disk('learner-attachments')->put('original.txt', 'original bytes');
        $this->original = $this->course->pdfs()->create([
            'title' => 'ملف الدرس', 'source_type' => 'upload', 'platform' => 'mobile',
            'file_path' => 'original.txt', 'storage_disk' => 'learner-attachments',
            'original_filename' => 'original.txt', 'file_extension' => 'txt',
            'mime_type' => 'text/plain', 'file_size' => 14, 'is_active' => true,
        ]);
    }

    public function test_dashboard_grant_admits_multiple_learners_and_disabling_preserves_existing_downloads(): void
    {
        CourseEnrollment::query()->where('course_id', $this->course->id)->delete();
        ProductionCourseCodeSchema::applySqliteBridge();
        $admin = User::query()->forceCreate(['name_ar' => 'مدير المنح', 'role' => 'admin', 'active' => true]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(CreateCourseCode::class)->fillForm([
            'name' => 'كود الكورس', 'course_id' => $this->course->id, 'max_uses' => 3,
        ])->call('create')->assertHasNoFormErrors();
        $code = CourseCode::query()->sole();
        self::assertNull($code->allowed_email_domains);
        $claim = ['code' => $code->code, 'course_id' => $this->course->id];
        $files = '/api/v1/courses/'.$this->course->id.'/pdfs';

        $this->app['auth']->forgetGuards();
        $this->getJson($files)->assertForbidden();
        $this->postJson('/api/v1/course-codes/redeem', $claim)
            ->assertOk()->assertJsonPath('data.access_type', 'scholarship');
        $file = $this->metadata($this->original->id);
        $downloadHeaders = ['X-Rokn-Download-Proof' => $file['download_proof']];
        $this->get($file['download_url'], $downloadHeaders)->assertOk();

        $second = User::query()->forceCreate(['email' => 'second@personal.test', 'role' => 'client', 'active' => true]);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/course-codes/redeem', $claim, ['Authorization' => 'Bearer '.$second->generateApiToken()])
            ->assertOk()->assertJsonPath('data.access_type', 'scholarship');

        $this->actingAs($admin, 'web');
        Livewire::test(EditCourseCode::class, ['record' => $code->id])->fillForm(['is_active' => false])
            ->call('save')->assertHasNoFormErrors();

        $third = User::query()->forceCreate(['email' => 'third@personal.test', 'role' => 'client', 'active' => true]);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/course-codes/redeem', $claim, ['Authorization' => 'Bearer '.$third->generateApiToken()])
            ->assertStatus(400)->assertJsonPath('message', CourseCodeRejection::DISABLED->message());
        self::assertSame(2, (int) $code->fresh()->used_count);

        $this->app['auth']->forgetGuards();
        $this->get($file['download_url'], $downloadHeaders)->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $this->getJson($files)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_original_signed_link_and_refresh_id_follow_two_publications_without_exposing_the_draft(): void
    {
        $before = $this->metadata($this->original->id);
        $beforeHeaders = ['X-Rokn-Download-Proof' => $before['download_proof']];
        $draft = $this->revisions->draftFor($this->course);
        $draft->pdfs()->firstOrFail()->forceFill([
            'source_type' => 'external', 'platform' => 'computer',
            'external_url' => 'https://files.example.test/large.zip',
            'file_path' => '', 'storage_disk' => null, 'original_filename' => null,
            'file_extension' => null, 'mime_type' => null, 'file_size' => null,
        ])->save();
        self::assertSame('upload', $this->metadata($this->original->id)['source_type']);
        $this->get($before['download_url'], $beforeHeaders)->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $this->publish($draft);

        $external = $this->metadata($this->original->id);
        self::assertNotSame($before['id'], $external['id']);
        self::assertSame('external', $external['source_type']);
        self::assertSame('computer', $external['platform']);
        self::assertNull($external['mime_type']);
        self::assertNull($external['file_size_bytes']);
        self::assertNotSame($before['download_version'], $external['download_version']);
        $this->get($before['download_url'], $beforeHeaders)->assertGone();
        $this->get($external['download_url'])->assertRedirect('https://files.example.test/large.zip');

        Storage::disk('learner-attachments')->put('replacement.txt', 'replacement bytes');
        $draft = $this->revisions->draftFor($this->course->fresh());
        $draft->pdfs()->firstOrFail()->forceFill([
            'source_type' => 'upload', 'platform' => 'mobile', 'external_url' => null,
            'file_path' => 'replacement.txt', 'storage_disk' => 'learner-attachments',
            'original_filename' => 'replacement.txt', 'file_extension' => 'txt',
            'mime_type' => 'text/plain', 'file_size' => 17,
        ])->save();
        $this->get($before['download_url'], $beforeHeaders)->assertGone();
        $this->publish($draft);

        $latest = $this->metadata($this->original->id);
        self::assertSame($latest['id'], $this->metadata($external['id'])['id']);
        self::assertSame('upload', $latest['source_type']);
        self::assertSame('mobile', $latest['platform']);
        self::assertNull($latest['external_url']);
        self::assertSame('replacement.txt', $latest['file_name']);
        self::assertNotSame($external['download_version'], $latest['download_version']);
        $this->get($external['download_url'])->assertForbidden();
        foreach ([$before, $latest] as $published) {
            $response = $this->get($published['download_url'], [
                'X-Rokn-Download-Proof' => $published['download_proof'],
            ])->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8');
            self::assertSame('replacement bytes', $response->streamedContent());
        }
        $this->getJson('/api/v1/courses/'.$this->course->id.'/pdfs')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $latest['id']);
        Http::assertNothingSent();
    }

    public function test_signed_browser_file_uses_the_current_published_attachment_and_stops_after_withdrawal(): void
    {
        $this->original->update(['platform' => 'computer']);
        $before = $this->metadata($this->original->id);
        self::assertSame('computer', $before['platform']);
        self::assertArrayNotHasKey('download_proof', $before);
        self::assertStringContainsString('/course-attachments/', $before['download_url']);
        $browser = ['Authorization' => ''];
        $original = $this->get($before['download_url'], $browser)->assertOk();
        self::assertSame('original bytes', $original->streamedContent());

        Storage::disk('learner-attachments')->put('replacement.txt', 'replacement bytes');
        $draft = $this->revisions->draftFor($this->course);
        $draft->pdfs()->firstOrFail()->update([
            'file_path' => 'replacement.txt', 'original_filename' => 'replacement.txt', 'file_size' => 17,
        ]);
        $unpublished = $this->get($before['download_url'], $browser)->assertOk();
        self::assertSame('original bytes', $unpublished->streamedContent());
        $this->publish($draft);

        $current = $this->metadata($this->original->id);
        self::assertNotSame($before['download_version'], $current['download_version']);
        foreach ([$before, $current] as $file) {
            $response = $this->get($file['download_url'], $browser)->assertOk();
            self::assertSame('replacement bytes', $response->streamedContent());
        }

        $draft = $this->revisions->draftFor($this->course->fresh());
        $draft->pdfs()->firstOrFail()->update(['is_active' => false]);
        $this->publish($draft);
        foreach ([$before, $current] as $file) {
            $this->get($file['download_url'], $browser)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    #[DataProvider('revocations')]
    public function test_old_published_identity_and_signed_link_cannot_bypass_current_revocation(string $reason): void
    {
        $before = $this->metadata($this->original->id);
        $this->publish($this->revisions->draftFor($this->course));
        if ($reason === 'hidden' || $reason === 'deleted') {
            $draft = $this->revisions->draftFor($this->course->fresh());
            $file = $draft->pdfs()->firstOrFail();
            if ($reason === 'hidden') {
                $file->update(['is_active' => false]);
            } else {
                $file->delete();
            }
            $this->publish($draft);
            $this->getJson('/api/v1/courses/'.$this->course->id.'/pdfs')->assertOk()->assertJsonCount(0, 'data');
        } elseif ($reason === 'unpublished') {
            $this->course->fresh()->forceFill(['is_coming_soon' => true])->save();
        } else {
            CourseEnrollment::query()->update(['is_active' => false]);
        }
        $this->getJson('/api/v1/courses/'.$this->course->id.'/pdfs/'.$this->original->id)
            ->assertStatus(in_array($reason, ['hidden', 'deleted'], true) ? 404 : 403);
        $this->get($before['download_url'], [
            'X-Rokn-Download-Proof' => $before['download_proof'],
        ])->assertStatus($reason === 'deleted' ? 404 : 403);
        Http::assertNothingSent();
    }

    public static function revocations(): array
    {
        return [['hidden'], ['deleted'], ['unpublished'], ['enrollment revoked']];
    }

    private function metadata(int $id): array
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson('/api/v1/courses/'.$this->course->id.'/pdfs/'.$id.'?transfer=1')
            ->assertOk()->json('data');
    }

    private function publish(Course $draft): void
    {
        $this->revisions->publish($draft->fresh(), (int) $draft->fresh()->authoring_version, true);
    }
}
