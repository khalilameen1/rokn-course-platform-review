<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\StudentResource;
use App\Filament\Resources\StudentResource\Pages\CreateStudent;
use App\Filament\Resources\StudentResource\Pages\EditStudent;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\PortfolioItem;
use App\Models\User;
use App\Services\BunnyDeliveryService;
use App\Services\PublicPortfolioService;
use App\Support\StudentEditorVersion;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class FilamentStudentProfileWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('public');
        $this->actingAs($this->user('admin'), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->withoutMiddleware(RequireAdminMfa::class);
    }

    public function test_native_creation_normalizes_identity_and_replays_the_same_receipt_with_its_photo(): void
    {
        $page = Livewire::test(CreateStudent::class);
        $page->assertFormFieldExists('phone', fn (TextInput $field): bool => $field->getExtraInputAttributes()['dir'] === 'ltr')
            ->assertFormFieldExists('image', fn (FileUpload $field): bool => $field->getVisibleJs() === null)
            ->assertFormFieldDoesNotExist('password')->assertFormFieldDoesNotExist('role');
        $data = ['name' => 'طالب جديد', 'email' => ' NEW@native.test ', 'phone' => '٠١٠٠٠٠٠٠٠٠١',
            'image' => UploadedFile::fake()->image('student.png', 24, 24)];
        $page->fillForm($data)->call('create')->assertHasNoFormErrors();
        $student = User::query()->where('email', 'new@native.test')->firstOrFail();
        self::assertSame('01000000001', $student->phone);
        self::assertSame('client', $student->role);
        self::assertNull($student->email_verified_at);
        self::assertNotNull($student->portfolio_slug);
        $initialAvatar = $student->profile_image_url;
        self::assertNotNull($initialAvatar);
        $page->call('create')->assertHasNoFormErrors();
        self::assertSame(1, User::withTrashed()->where('authoring_request_id', $page->instance()->creationIntent)->count());
        self::assertSame($initialAvatar, $student->fresh()->profile_image_url);
    }

    public function test_native_profile_update_invalidates_verification_and_refuses_stale_editor(): void
    {
        $student = $this->user();
        $student->forceFill(['email_verified_at' => now()])->save();
        $stale = Livewire::test(EditStudent::class, ['record' => $student->id]);
        Livewire::test(EditStudent::class, ['record' => $student->id])->fillForm([
            'name' => 'اسم معدل', 'email' => 'updated@native.test', 'phone' => '01000000002',
        ])->call('save')->assertHasNoFormErrors();
        self::assertNull($student->fresh()->email_verified_at);
        $stale->fillForm(['name' => 'لا يستبدل الأحدث', 'email' => 'stale@native.test', 'phone' => '01000000003'])->call('save');
        self::assertSame('updated@native.test', $student->fresh()->email);
        self::assertSame('اسم معدل', $student->fresh()->getRawOriginal('name'));
    }

    public function test_students_can_be_edited_without_a_phone_while_dashboard_creation_requires_one(): void
    {
        $student = $this->user();
        $student->forceFill(['phone' => null])->save();
        Livewire::test(EditStudent::class, ['record' => $student->id])
            ->fillForm(['name' => 'حساب اجتماعي'])->call('save')->assertHasNoFormErrors();
        self::assertNull($student->fresh()->phone);
        self::assertSame('حساب اجتماعي', $student->fresh()->name);

        $other = $this->user();
        Livewire::test(EditStudent::class, ['record' => $other->id])
            ->fillForm(['phone' => ''])->call('save')->assertHasNoFormErrors();
        self::assertNull($other->fresh()->phone);

        Livewire::test(CreateStudent::class)->fillForm(['name' => 'طالب جديد', 'email' => 'new@example.test'])
            ->call('create')->assertHasFormErrors(['phone' => 'required']);
    }

    public function test_account_and_staff_edits_refresh_only_the_public_identity(): void
    {
        $this->mock(BunnyDeliveryService::class)->shouldReceive('storageUrl')
            ->andReturnUsing(fn (string $path) => 'https://cdn.rokn.test/'.$path);
        $owner = $this->user();
        $owner->forceFill(['phone' => null, 'profile_image' => 'profiles/old.jpg', 'name_ar' => 'اسم قديم',
            'portfolio_slug' => 'rokn-'.strtolower(Str::random(24))])->save();
        $work = PortfolioItem::query()->create(['user_id' => $owner->id, 'title' => 'Selected work', 'is_public' => true]);
        $work->mediaFiles()->create(['file_type' => 'image', 'file_path' => 'portfolio/selected.jpg']);
        $this->actingAs($owner, 'api')->postJson("/api/v1/portfolio/{$work->id}/finalize", ['publish' => true])->assertOk();
        $work->update(['title' => 'Unpublished title']);
        $draft = PortfolioItem::query()->create(['user_id' => $owner->id, 'title' => 'Other work', 'is_public' => true]);
        $draft->mediaFiles()->create(['file_type' => 'image', 'file_path' => 'portfolio/draft.jpg']);
        $owner->update(['portfolio_skills' => ['Draft skill']]);

        $payload = ['name' => 'اسم جديد', 'portfolio_headline' => 'مصمم',
            'profile_image' => UploadedFile::fake()->image('new.png', 32, 32)->size(2), 'client_request_id' => (string) Str::uuid()];
        $this->actingAs($owner->fresh(), 'api')->postJson('/api/v1/user/profile', $payload)->assertOk();
        $public = app(PublicPortfolioService::class)->find($owner->portfolio_slug);
        self::assertSame('اسم جديد', $public['profile']['name']);
        self::assertSame('مصمم', $public['profile']['headline']);
        self::assertNotNull($public['profile']['image_url']);
        self::assertSame($owner->fresh()->profile_image_url, $public['profile']['image_url']);
        self::assertSame([], $public['profile']['skills']);
        self::assertSame([$work->public_id], array_column($public['projects'], 'public_id'));
        self::assertSame('Selected work', $public['projects'][0]['title']);
        $this->getJson('/api/v1/portfolio-profile')->assertOk()->assertJsonPath('data.has_unpublished_changes', true);

        $this->actingAs($this->user('admin'), 'web')->put(route('admin.users.update', $owner), [
            'name' => 'اسم مصحح', 'email' => $owner->email, 'editor_version' => StudentEditorVersion::for($owner->fresh()),
        ])->assertRedirect(route('admin.users.show', $owner))->assertSessionHasNoErrors();
        $this->get(route('portfolio.public', $owner->portfolio_slug))->assertOk()
            ->assertSee('اسم مصحح')->assertSee('مصمم')->assertDontSee('Unpublished title')->assertDontSee('Draft skill');
        self::assertNull($owner->fresh()->phone);
    }

    public function test_new_dashboard_name_uses_the_learner_limit(): void
    {
        Livewire::test(CreateStudent::class)->fillForm([
            'name' => str_repeat('م', 121), 'email' => 'length@example.test', 'phone' => '01000000019',
        ])->call('create')->assertHasFormErrors(['name' => 'max']);
        self::assertFalse(User::query()->where('email', 'length@example.test')->exists());
    }

    public function test_duplicate_contact_validation_and_staff_boundary_are_kept(): void
    {
        $student = $this->user();
        Livewire::test(CreateStudent::class)->fillForm(['name' => 'طالب آخر', 'email' => $student->email, 'phone' => $student->phone])
            ->call('create')->assertHasFormErrors(['email' => 'unique', 'phone' => 'unique']);
        Livewire::test(EditStudent::class, ['record' => auth('web')->id()])->assertNotFound();
        self::assertFalse(StudentResource::canDelete($student));
        $this->actingAs($this->user('moderator'), 'web');
        Livewire::test(CreateStudent::class)->assertForbidden();
        Livewire::test(EditStudent::class, ['record' => $student->id])->assertForbidden();
    }

    public function test_saved_editor_urls_redirect_to_the_single_native_editor(): void
    {
        $student = $this->user();
        $this->get(route('admin.users.create'))->assertRedirect(StudentResource::getUrl('create'));
        $this->get(route('admin.users.edit', $student))->assertRedirect(StudentResource::getUrl('edit', ['record' => $student->id]));
    }

    private function user(string $role = 'client'): User
    {
        return User::query()->forceCreate(['name' => 'حساب '.$role, 'email' => Str::uuid().'@student-native.test',
            'phone' => '2010'.random_int(10000000, 99999999), 'role' => $role, 'active' => true]);
    }
}
