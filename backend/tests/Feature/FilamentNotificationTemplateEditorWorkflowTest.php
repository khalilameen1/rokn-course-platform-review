<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\NotificationCampaignResource;
use App\Filament\Resources\NotificationCampaignResource\Pages\CreateNotificationCampaign;
use App\Filament\Resources\NotificationTemplateResource;
use App\Filament\Resources\NotificationTemplateResource\Pages\EditNotificationTemplate;
use App\Http\Middleware\RequireAdminMfa;
use App\Models\AdminNotification;
use App\Models\StudentNotification;
use App\Models\User;
use App\Services\AdminNotificationTemplateAuthoringService;
use App\Support\BusinessClock;
use App\Support\NotificationAudience;
use App\Support\NotificationRecipientSelector;
use App\Support\NotificationTemplateEditorVersion;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

final class FilamentNotificationTemplateEditorWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Storage::fake('public');
        Queue::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs(User::query()->forceCreate(['name_ar' => 'المدير', 'role' => 'admin', 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
    }

    public function test_native_edit_preserves_media_local_time_and_legacy_identity(): void
    {
        $starts = BusinessClock::now()->addDay()->format('Y-m-d\TH:i');
        $record = AdminNotification::query()->create($this->fields());
        Livewire::test(EditNotificationTemplate::class, ['record' => $record->id])
            ->fillForm(['starts_at' => $starts, 'link' => '/wallet', 'image' => UploadedFile::fake()->image('announcement.png')])
            ->call('save')->assertHasNoFormErrors();
        $record->refresh()->load('photo');
        self::assertNull($record->system_key);
        self::assertSame('announcement', $record->surface);
        self::assertSame('rokn://wallet', $record->link);
        self::assertSame(BusinessClock::localInputToUtc($starts)->getTimestamp(), $record->starts_at->getTimestamp());
        $original = $record->photo->path;
        Storage::disk('public')->assertExists($original);
        Livewire::test(EditNotificationTemplate::class, ['record' => $record->id])->assertSet('data.starts_at', $starts)
            ->fillForm(['title_ar' => 'الإعلان الأحدث', 'image' => UploadedFile::fake()->image('replacement.png')])
            ->call('save')->assertHasNoFormErrors();
        $record->refresh()->load('photo');
        self::assertSame($starts, BusinessClock::forDateTimeInput($record->starts_at));
        self::assertNotSame($original, $record->photo->path);
        Storage::disk('public')->assertExists($record->photo->path);
        self::assertSame(1, $record->allPhotos()->count());
        Livewire::test(EditNotificationTemplate::class, ['record' => $record->id])->fillForm(['remove_image' => true])
            ->call('save')->assertHasNoFormErrors();
        self::assertSame(0, $record->allPhotos()->count());
        Http::assertNothingSent();
    }

    public function test_native_validation_rejects_unknown_variables_invalid_links_dead_buttons_and_bad_schedule(): void
    {
        $record = AdminNotification::query()->create($this->fields());
        foreach ([
            ['title_ar' => 'عنوان {unknown}', 'field' => 'title_ar'],
            ['link' => 'https://evil.example/payment', 'field' => 'link'],
            ['action_label_ar' => '', 'field' => 'action_label_ar'],
            ['link' => '', 'field' => 'link'],
            ['priority' => 1001, 'field' => 'priority'],
            ['starts_at' => '2026-12-20T12:00', 'ends_at' => '2026-12-19T12:00', 'field' => 'ends_at'],
        ] as $case) {
            $field = $case['field'];
            unset($case['field']);
            Livewire::test(EditNotificationTemplate::class, ['record' => $record->id])->fillForm($case)
                ->call('save')->assertHasFormErrors([$field]);
        }
        self::assertSame($this->fields()['title_ar'], $record->fresh()->title_ar);
    }

    public function test_template_cooldown_is_described_as_a_recipient_filter_and_controls_eligibility(): void
    {
        $record = AdminNotification::query()->where('system_key', 'course_promotion')->sole();
        $student = User::query()->forceCreate(['name_ar' => 'طالب', 'role' => 'client', 'active' => true,
            'marketing_notifications_enabled' => true]);
        StudentNotification::query()->create(['user_id' => $student->id, 'notification_type' => 'new_course',
            'title_ar' => 'كورس جديد', 'title_en' => 'New course', 'message_ar' => 'افتح الكورس', 'message_en' => 'View course']);
        $eligible = fn (): bool => NotificationRecipientSelector::students('course_promotion', NotificationAudience::ALL, null)
            ->whereKey($student->id)->exists();

        Livewire::test(EditNotificationTemplate::class, ['record' => $record->id])
            ->assertSee('مهلة إعادة الإرسال بالساعات')
            ->assertSee('تستبعد من الجمهور من وصله إشعار من نفس النوع أو نوع مرتبط خلال المهلة')
            ->assertFormFieldIsHidden('title_ar')->assertFormFieldIsHidden('is_active')
            ->assertFormFieldIsHidden('link')->assertSee('إعداد جمهور الحملات')
            ->fillForm(['cooldown_hours' => 6])->call('save')->assertHasNoFormErrors();
        self::assertNull($record->fresh()->link);
        self::assertFalse($eligible());

        Livewire::test(EditNotificationTemplate::class, ['record' => $record->id])
            ->fillForm(['cooldown_hours' => 0])->call('save')->assertHasNoFormErrors();
        self::assertTrue($eligible());
    }

    public function test_welcome_policy_is_fixed_while_authored_copy_and_required_buttons_are_preserved(): void
    {
        $welcome = AdminNotification::query()->where('system_key', 'guest_registration_prompt')->sole();
        $page = Livewire::test(EditNotificationTemplate::class, ['record' => $welcome->id])
            ->assertFormFieldIsDisabled('surface')->assertFormFieldIsDisabled('cooldown_hours')
            ->assertFormFieldIsDisabled('priority')->assertFormFieldIsDisabled('is_dismissible')
            ->assertFormFieldIsHidden('link')->assertSee('العدد من مكافأة الترحيب');
        $page->fillForm(['title_ar' => 'هديتك الخاصة جاهزة', 'description_ar' => '', 'is_active' => true,
            'action_label_ar' => 'تسجيل الدخول لاستلام الهدية', 'secondary_action_label_ar' => 'تابع كزائر',
            'surface' => 'announcement', 'priority' => 999, 'cooldown_hours' => 88, 'is_dismissible' => false,
            'system_key' => 'new_course', 'link' => '/wallet'])->call('save')->assertHasNoFormErrors();
        $welcome->refresh();
        self::assertSame('guest_registration_prompt', $welcome->system_key);
        self::assertSame('هديتك الخاصة جاهزة', $welcome->title_ar);
        self::assertSame('', $welcome->description_ar);
        self::assertSame('guest_prompt', $welcome->surface);
        self::assertSame(10, $welcome->priority);
        self::assertSame(0, $welcome->cooldown_hours);
        self::assertTrue($welcome->is_dismissible);
        self::assertNull($welcome->link);
        foreach (['action_label_ar', 'secondary_action_label_ar'] as $field) {
            Livewire::test(EditNotificationTemplate::class, ['record' => $welcome->id])->fillForm([$field => '', 'is_active' => true])
                ->call('save')->assertHasFormErrors([$field]);
        }
    }

    public function test_non_welcome_templates_require_copy_and_a_destination_for_the_action(): void
    {
        $template = AdminNotification::query()->where('system_key', 'coin_offer')->sole();
        Livewire::test(EditNotificationTemplate::class, ['record' => $template->id])
            ->fillForm(['description_ar' => '', 'action_label_ar' => 'افتح الرصيد', 'link' => '', 'is_active' => true])
            ->call('save')->assertHasFormErrors(['description_ar', 'link']);
    }

    public function test_stale_native_editor_cannot_replace_a_newer_copy_or_photo(): void
    {
        $record = AdminNotification::query()->create($this->fields());
        $page = Livewire::test(EditNotificationTemplate::class, ['record' => $record->id]);
        $record->update(['title_ar' => 'النسخة الأحدث']);
        $page->fillForm(['title_ar' => 'نسخة قديمة'])->call('save')->assertNotified('تغيّر القالب أثناء التعديل');
        self::assertSame('النسخة الأحدث', $record->fresh()->title_ar);
        $page = Livewire::test(EditNotificationTemplate::class, ['record' => $record->id]);
        $record->allPhotos()->create(['type' => 'featured', 'path' => 'notifications/new.png']);
        $page->fillForm(['title_ar' => 'نسخة قديمة'])->call('save')->assertNotified('تغيّر القالب أثناء التعديل');
        self::assertSame(1, $record->allPhotos()->count());
    }

    public function test_owning_service_enforces_shared_journey_invariants_without_a_form(): void
    {
        $writer = app(AdminNotificationTemplateAuthoringService::class);
        $record = AdminNotification::query()->create($this->fields());
        foreach ([['surface' => 'retention', 'field' => 'surface'], ['link' => null, 'field' => 'link'],
            ['action_label_ar' => '', 'field' => 'action_label_ar']] as $case) {
            $field = $case['field'];
            unset($case['field']);
            try {
                $writer->update((int) $record->id, $case, NotificationTemplateEditorVersion::for($record), null, false);
                self::fail('Writer must reject an unread message or dead action.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey($field, $exception->errors());
            }
        }
        $writer->update((int) $record->id, [...$this->fields(), 'system_key' => 'invented_event'],
            NotificationTemplateEditorVersion::for($record), null, false);
        self::assertNull($record->fresh()->system_key);
    }

    public function test_saved_editor_urls_redirect_and_ordinary_moderators_cannot_author(): void
    {
        $record = AdminNotification::query()->create($this->fields());
        $this->get(route('admin.admin_notifications.create'))->assertRedirect(NotificationCampaignResource::getUrl('create'));
        $this->get(route('admin.admin_notifications.edit', $record))->assertRedirect(NotificationTemplateResource::getUrl('edit', ['record' => $record->id]));
        auth('web')->user()->forceFill(['role' => 'moderator'])->save();
        Livewire::test(CreateNotificationCampaign::class)->assertForbidden();
        Livewire::test(EditNotificationTemplate::class, ['record' => $record->id])->assertForbidden();
    }

    public function test_editor_only_offers_and_accepts_variables_available_to_its_event(): void
    {
        $welcome = AdminNotification::query()->where('system_key', 'guest_registration_prompt')->sole();
        $page = Livewire::test(EditNotificationTemplate::class, ['record' => $welcome->id])
            ->assertSee('المتغيرات المتاحة {coins}')->assertDontSee('{course}');
        foreach (['title_ar', 'title_en', 'description_ar', 'description_en',
            'action_label_ar', 'action_label_en', 'secondary_action_label_ar', 'secondary_action_label_en'] as $field) {
            $original = $welcome->getAttribute($field);
            $page->fillForm([$field => 'افتح {course}'])->call('save')->assertHasFormErrors([$field]);
            $page->fillForm([$field => $original]);
        }
        $page->fillForm(['action_label_ar' => 'استلم {coins} عملة'])->call('save')->assertHasNoFormErrors();
        self::assertSame('استلم {coins} عملة', $welcome->fresh()->action_label_ar);

        $manual = AdminNotification::query()->create($this->fields());
        Livewire::test(EditNotificationTemplate::class, ['record' => $manual->id])
            ->assertDontSee('المتغيرات المتاحة')->fillForm(['title_ar' => 'عنوان {coins}'])
            ->call('save')->assertHasFormErrors(['title_ar']);
    }

    public function test_campaign_policy_editor_only_changes_the_live_cooldown_setting(): void
    {
        foreach (['course_promotion', 'continue_course'] as $key) {
            $record = AdminNotification::query()->where('system_key', $key)->sole();
            $before = $record->only(['title_ar', 'description_ar', 'link', 'is_active', 'starts_at', 'ends_at', 'priority']);
            $page = Livewire::test(EditNotificationTemplate::class, ['record' => $record->id]);
            foreach (['title_ar', 'description_ar', 'action_label_ar', 'surface', 'is_active',
                'is_dismissible', 'priority', 'starts_at', 'ends_at', 'image'] as $field) {
                $page->assertFormFieldIsHidden($field);
            }
            $page->assertSee('إعداد جمهور الحملات')->fillForm(['cooldown_hours' => 6])
                ->call('save')->assertHasNoFormErrors();
            self::assertSame(6, $record->fresh()->cooldown_hours);
            self::assertEquals($before, $record->fresh()->only(array_keys($before)));
            $page->fillForm(['cooldown_hours' => 0])->call('save')->assertHasNoFormErrors();
            self::assertSame(0, $record->fresh()->cooldown_hours);
        }
    }

    private function fields(): array
    {
        return ['system_key' => null, 'surface' => 'announcement', 'title_ar' => 'إعلان القالب الجديد',
            'description_ar' => 'نص الإعلان الجديد', 'link' => '/wallet', 'action_label_ar' => 'افتح الرصيد',
            'priority' => 100, 'cooldown_hours' => 72, 'is_active' => true, 'is_dismissible' => true];
    }
}
