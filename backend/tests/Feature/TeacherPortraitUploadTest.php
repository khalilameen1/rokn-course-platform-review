<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\TeacherResource;
use App\Filament\Resources\TeacherResource\Pages\CreateTeacher;
use App\Filament\Resources\TeacherResource\Pages\EditTeacher;
use App\Http\Middleware\RequireAdminMfa;
use App\Http\Resources\BaseCourseResource;
use App\Models\Course;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class TeacherPortraitUploadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The upload ledger must commit before bytes are written. This test
        // therefore owns a fresh in-memory database instead of running inside
        // RefreshDatabase's outer transaction.
        $this->artisan('migrate:fresh')->assertExitCode(0);
    }

    public function test_uploaded_portrait_survives_create_and_replacement_across_dashboard_and_course_contracts(): void
    {
        Storage::fake('public');
        $moderator = $this->dashboardUser();
        $this->withoutMiddleware(RequireAdminMfa::class);

        $this->actingAs($moderator);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(CreateTeacher::class)->fillForm([
            'name_ar' => 'محاضر بصورة',
            'name_en' => 'Portrait Instructor',
            'job_title' => 'محاضر رسوم',
            'bio_ar' => 'نبذة عامة',
            'active' => '1',
            'authoring_request_id' => (string) Str::uuid(),
            'image' => $this->uploadedPortrait('portrait-one.png'),
        ])->call('create')->assertHasNoFormErrors();

        $teacher = User::query()
            ->where('role', 'teacher')
            ->where('name_ar', 'محاضر بصورة')
            ->with('photo')
            ->firstOrFail();
        $firstPath = (string) $teacher->photo?->path;
        $firstUrl = Storage::disk('public')->url($firstPath);
        self::assertNotSame('', $firstPath);
        Storage::disk('public')->assertExists($firstPath);
        self::assertSame($firstUrl, $teacher->profile_image_url);

        $this->actingAs($moderator)
            ->get(TeacherResource::getUrl())
            ->assertOk()
            ->assertSee($firstUrl, false);
        $this->actingAs($moderator)
            ->get(TeacherResource::getUrl('view', ['record' => $teacher->id]))
            ->assertOk()
            ->assertSee($firstUrl, false);
        $this->actingAs($moderator)
            ->get(TeacherResource::getUrl('edit', ['record' => $teacher->id]))
            ->assertOk();
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(EditTeacher::class, ['record' => $teacher->id])
            ->assertFormFieldExists('image', fn (FileUpload $field): bool => collect($field->getUploadedFiles())->pluck('url')->contains($firstUrl));

        $teacher->forceFill(['profile_image' => 'users/imported-profile.jpg'])->save();
        $teacher->refresh()->load('photo');
        self::assertSame($firstUrl, $teacher->profile_image_url);

        $course = Course::factory()->create([
            'tenant_id' => 1,
            'teacher_id' => $teacher->id,
            'is_coming_soon' => true,
            'is_catalog_visible' => true,
        ]);
        $course->teachers()->attach($teacher);
        $course->load(['teachers.photo', 'classifications', 'accessPlans', 'modules.sections.sectionable']);
        self::assertSame(
            $firstUrl,
            data_get((new BaseCourseResource($course))->resolve(), 'teachers.0.image')
        );

        $this->actingAs($moderator);
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        Livewire::test(EditTeacher::class, ['record' => $teacher->id])->fillForm(['image' => []])->fillForm([
            ...$this->publicProfilePayload($teacher),
            'image' => $this->uploadedPortrait('portrait-two.png', 24),
        ])->call('save')->assertHasNoFormErrors();

        $teacher->refresh()->load('photo');
        $secondPath = (string) $teacher->photo?->path;
        $secondUrl = Storage::disk('public')->url($secondPath);
        self::assertNotSame($firstPath, $secondPath);
        self::assertSame(1, $teacher->allPhotos()->where('type', 'featured')->count());
        self::assertFalse($teacher->allPhotos()->where('path', $firstPath)->exists());
        Storage::disk('public')->assertExists($secondPath);
        self::assertSame($secondUrl, $teacher->profile_image_url);

        $this->actingAs($moderator)
            ->get(TeacherResource::getUrl())
            ->assertOk()
            ->assertSee($secondUrl, false)
            ->assertDontSee($firstUrl, false);

        $course->refresh()->load(['teachers.photo', 'classifications', 'accessPlans', 'modules.sections.sectionable']);
        self::assertSame(
            $secondUrl,
            data_get((new BaseCourseResource($course))->resolve(), 'teachers.0.image')
        );
    }

    /** @return array<string, mixed> */
    private function publicProfilePayload(User $teacher): array
    {
        return [
            'name_ar' => $teacher->name_ar,
            'name_en' => $teacher->name_en,
            'job_title' => $teacher->job_title,
            'bio_ar' => $teacher->bio_ar,
            'bio_en' => $teacher->bio_en,
            'active' => '1',
            'editor_version' => hash('sha256', json_encode([
                $teacher->name_ar,
                $teacher->name_en,
                $teacher->email,
                $teacher->phone,
                $teacher->job_title,
                $teacher->bio_ar,
                $teacher->bio_en,
                (bool) $teacher->active,
                $teacher->photo?->path,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ];
    }

    private function dashboardUser(): User
    {
        $user = new User;
        $user->forceFill([
            'name_ar' => 'محرر المحتوى',
            'email' => 'portrait-editor@example.test',
            'password' => Hash::make('dashboard-password'),
            'role' => 'moderator',
            'active' => true,
        ])->save();

        return $user;
    }

    private function uploadedPortrait(string $name, int $size = 16): UploadedFile
    {
        return UploadedFile::fake()->image($name, $size, $size);
    }
}
