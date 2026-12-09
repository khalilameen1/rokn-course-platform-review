<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminNotification;
use App\Models\User;
use App\Services\AdminNotificationTemplateAuthoringService;
use App\Services\EngagementMessageService;
use App\Services\StudentNotificationService;
use App\Support\NotificationTemplateEditorVersion;
use App\Support\StudentNotificationIntent;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class NotificationTemplateVariablesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Bus::fake();
        Http::preventStrayRequests();
    }

    public function test_writer_checks_every_copy_field_against_the_locked_event_identity(): void
    {
        $writer = app(AdminNotificationTemplateAuthoringService::class);
        $record = AdminNotification::query()->where('system_key', 'guest_registration_prompt')->sole();
        foreach (['title_ar', 'title_en', 'description_ar', 'description_en',
            'action_label_ar', 'action_label_en', 'secondary_action_label_ar', 'secondary_action_label_en'] as $field) {
            $before = $record->getAttribute($field);
            try {
                $writer->update($record->id, [$field => 'افتح {course}', 'system_key' => 'new_course'],
                    NotificationTemplateEditorVersion::for($record), null, false);
                self::fail('A supplied event key must not authorize an unavailable variable.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey($field, $error->errors());
            }
            self::assertSame($before, $record->fresh()->getAttribute($field));
        }
        $writer->update($record->id, ['action_label_ar' => 'استلم {coins} عملة'],
            NotificationTemplateEditorVersion::for($record), null, false);
        self::assertSame('guest_registration_prompt', $record->fresh()->system_key);
        self::assertSame('استلم ٠ عملة', app(EngagementMessageService::class)
            ->publicMessage('guest_registration_prompt', ['coins' => 0])['action_label_ar']);
    }

    public function test_saved_template_reaches_the_inbox_with_zero_and_literal_replacement_text(): void
    {
        $record = AdminNotification::query()->where('system_key', 'coins_claimed')->sole();
        app(AdminNotificationTemplateAuthoringService::class)->update($record->id, [
            'title_ar' => 'مكافأة {task}', 'title_en' => 'Reward {task}',
            'description_ar' => '{coins} عملة من {task}', 'description_en' => '{coins} coins from {task}',
            'action_label_ar' => 'رصيد {coins}', 'action_label_en' => 'Balance {coins}',
            'link' => '/wallet', 'is_active' => true,
        ], NotificationTemplateEditorVersion::for($record), null, false);
        $receipt = app(StudentNotificationService::class)->notifyUser($this->student(), new StudentNotificationIntent(
            notificationType: 'coins_claimed', titleAr: 'عنوان بديل', titleEn: 'Fallback title',
            messageAr: 'نص بديل', messageEn: 'Fallback body',
            templateVariables: ['coins' => 0, 'task' => 'مهمة {coins}']
        ));
        self::assertSame('٠ عملة من مهمة {coins}', $receipt->message_ar);
        self::assertSame('0 coins from مهمة {coins}', $receipt->message_en);
        self::assertSame('رصيد ٠', $receipt->action_label_ar);
        self::assertSame('Balance 0', $receipt->action_label_en);
        self::assertSame('rokn://wallet', $receipt->link);
    }

    public function test_missing_event_data_uses_fallback_without_inventing_welcome_coins(): void
    {
        AdminNotification::query()->where('system_key', 'coins_claimed')->update([
            'is_active' => true, 'title_ar' => 'مكافأتك وصلت', 'title_en' => 'Reward received',
            'description_ar' => '{coins} عملة', 'description_en' => 'Task {missing}',
            'action_label_ar' => 'افتح {course}', 'action_label_en' => 'View {missing}',
        ]);
        $receipt = app(StudentNotificationService::class)->notifyUser($this->student(), new StudentNotificationIntent(
            notificationType: 'coins_claimed', titleAr: 'عنوان بديل', titleEn: 'Fallback title',
            messageAr: 'تم تسجيل المكافأة', messageEn: 'Reward recorded',
            templateVariables: ['course' => 'Not part of this event']
        ));
        self::assertSame('مكافأتك وصلت', $receipt->title_ar);
        self::assertSame('Reward received', $receipt->title_en);
        self::assertSame('تم تسجيل المكافأة', $receipt->message_ar);
        self::assertSame('Reward recorded', $receipt->message_en);
        self::assertSame('افتح المحفظة', $receipt->action_label_ar);
        self::assertSame('View balance', $receipt->action_label_en);
    }

    private function student(): User
    {
        return User::query()->forceCreate(['name_ar' => 'طالب', 'email' => 'template@example.test',
            'role' => 'client', 'active' => true]);
    }
}
