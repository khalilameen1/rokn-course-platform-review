<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminNotificationsController;
use App\Models\AdminNotification;
use App\Services\AdminAuthoringCreateIntentService;
use App\Services\AdminNotificationTemplateAuthoringService;
use App\Support\NotificationTemplateEditorVersion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class AdminNotificationTemplateOwnershipTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('testing', app()->environment());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('public');
        foreach ([AdminNotificationsController::class, AdminAuthoringCreateIntentService::class] as $adapter) {
            $this->app->bind($adapter, static function (): never {
                throw new \LogicException('Template authoring must not resolve HTTP adapters.');
            });
        }
    }

    public function test_copy_edit_preserves_schedule_actions_and_flags_until_explicitly_cleared(): void
    {
        $writer = app(AdminNotificationTemplateAuthoringService::class);
        $template = AdminNotification::query()->create([...$this->payload(), 'title_en' => 'Original title',
            'starts_at' => '2026-12-01 09:00', 'ends_at' => '2026-12-03 10:00']);
        $before = $template->fresh();
        $writer->update($template->id, ['title_ar' => 'عنوان جديد'], NotificationTemplateEditorVersion::for($before), null, false);
        $after = $template->fresh();
        foreach (['title_en', 'starts_at', 'ends_at', 'link', 'action_label_ar', 'is_active', 'is_dismissible'] as $field) {
            self::assertEquals($before->{$field}, $after->{$field}, $field);
        }
        $writer->update($template->id, ['ends_at' => null, 'link' => null, 'action_label_ar' => null, 'is_active' => false],
            NotificationTemplateEditorVersion::for($after), null, false);
        $after = $template->fresh();
        self::assertNull($after->ends_at);
        self::assertNull($after->link);
        self::assertFalse($after->is_active);
    }

    public function test_update_and_delete_reject_stale_photo_version_without_losing_current_content(): void
    {
        $writer = app(AdminNotificationTemplateAuthoringService::class);
        $template = AdminNotification::query()->create($this->payload());
        $stale = NotificationTemplateEditorVersion::for($template->fresh());
        $writer->update((int) $template->id, $this->payload(), $stale, UploadedFile::fake()->image('new.png', 24, 24), false);
        self::assertNotSame($stale, NotificationTemplateEditorVersion::for($template->fresh()));
        foreach (['update', 'delete'] as $operation) {
            try {
                if ($operation === 'update') {
                    $writer->update((int) $template->id, [...$this->payload(), 'title_ar' => 'لا يحفظ'], $stale, null, true);
                } else {
                    $writer->deleteOrDisable((int) $template->id, $stale);
                }
                self::fail('A stale editor cannot '.$operation.' the template.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('editor_version', $error->errors());
            }
        }
        self::assertSame($this->payload()['title_ar'], $template->fresh()->title_ar);
        self::assertSame(1, $template->allPhotos()->count());
        $writer->update((int) $template->id, $this->payload(), NotificationTemplateEditorVersion::for($template->fresh()), null, true);
        self::assertSame(0, $template->allPhotos()->count());
    }

    public function test_system_template_key_is_immutable_and_deletion_only_disables_it(): void
    {
        $writer = app(AdminNotificationTemplateAuthoringService::class);
        $input = [...$this->payload(), 'system_key' => 'course_completed', 'surface' => 'transactional'];
        $template = AdminNotification::query()->where('system_key', 'course_completed')->sole();
        $writer->update((int) $template->id, $input, NotificationTemplateEditorVersion::for($template), null, false);
        $writer->update((int) $template->id, [...$input, 'system_key' => 'certificate_ready'], NotificationTemplateEditorVersion::for($template->fresh()), null, false);
        self::assertSame('course_completed', $template->fresh()->system_key);
        self::assertTrue($writer->deleteOrDisable((int) $template->id, NotificationTemplateEditorVersion::for($template->fresh())));
        self::assertNotNull($template->fresh());
        self::assertFalse($template->fresh()->is_active);
        $manual = AdminNotification::query()->create($this->payload());
        self::assertFalse($writer->deleteOrDisable((int) $manual->id, NotificationTemplateEditorVersion::for($manual->fresh())));
        self::assertNull(AdminNotification::find($manual->id));
    }

    public function test_campaign_policy_writer_rejects_retired_controls_and_ignores_obsolete_version_inputs(): void
    {
        $writer = app(AdminNotificationTemplateAuthoringService::class);
        foreach (['course_promotion', 'continue_course'] as $key) {
            $record = AdminNotification::query()->where('system_key', $key)->sole();
            $version = NotificationTemplateEditorVersion::for($record);
            $record->update(['description_ar' => 'نص قديم غير مستخدم', 'is_active' => false]);
            self::assertSame($version, NotificationTemplateEditorVersion::for($record));
            $writer->update($record->id, ['cooldown_hours' => 6], $version, null, false);
            $record->refresh();
            self::assertSame(6, $record->cooldown_hours);
            $version = NotificationTemplateEditorVersion::for($record);
            $writer->update($record->id, [], $version, null, false);
            self::assertSame(6, $record->fresh()->cooldown_hours);
            foreach (['title_ar' => 'نص غير مؤثر', 'is_active' => true, 'starts_at' => null, 'cooldown_hours' => -1] as $field => $value) {
                try {
                    $writer->update($record->id, [$field => $value], $version, null, false);
                    self::fail('Policy must reject an unused setting or invalid cooldown.');
                } catch (ValidationException $error) {
                    self::assertArrayHasKey($field, $error->errors());
                }
            }
            try {
                $writer->deleteOrDisable($record->id, $version);
                self::fail('A campaign policy has no template activation control.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('system_key', $error->errors());
            }
            $writer->update($record->id, ['cooldown_hours' => 0], $version, null, false);
            self::assertSame(0, $record->fresh()->cooldown_hours);
            try {
                $writer->update($record->id, ['cooldown_hours' => 12], $version, null, false);
                self::fail('A stale editor must not undo the current cooldown.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('editor_version', $error->errors());
            }
            self::assertSame(0, $record->fresh()->cooldown_hours);
        }
    }

    private function payload(): array
    {
        return ['system_key' => null, 'surface' => 'announcement', 'title_ar' => 'رصيدك جاهز',
            'title_en' => '', 'description_ar' => 'شاهد رصيدك من العملات', 'description_en' => '',
            'link' => 'rokn://wallet', 'action_label_ar' => 'افتح الرصيد',
            'priority' => 20, 'cooldown_hours' => 0, 'is_active' => true, 'is_dismissible' => true];
    }
}
