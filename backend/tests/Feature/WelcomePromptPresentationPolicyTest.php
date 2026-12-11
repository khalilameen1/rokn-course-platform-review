<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminNotification;
use App\Models\RewardRule;
use App\Services\AdminNotificationTemplateAuthoringService;
use App\Support\NotificationTemplateEditorVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class WelcomePromptPresentationPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_read_projects_effective_policy_without_rewriting_old_copy_or_reward(): void
    {
        $template = $this->welcome();
        $template->update([
            'surface' => 'announcement', 'is_dismissible' => false,
            'cooldown_hours' => 72, 'priority' => 88, 'link' => '/wallet',
            'title_ar' => 'هديتك الخاصة جاهزة', 'action_label_ar' => 'استلم هديتك',
            'secondary_action_label_ar' => 'أكمل التصفح',
        ]);
        RewardRule::query()->where('event_key', 'welcome_bonus')->update(['coins_amount' => 137]);
        $before = $template->fresh()->getAttributes();

        $this->getJson('/api/v1/engagement/messages/guest_registration_prompt')->assertOk()
            ->assertJsonPath('data.surface', 'guest_prompt')
            ->assertJsonPath('data.dismissible', true)
            ->assertJsonPath('data.cooldown_hours', 0)
            ->assertJsonPath('data.link', null)
            ->assertJsonPath('data.title_ar', 'هديتك الخاصة جاهزة')
            ->assertJsonPath('data.action_label_ar', 'استلم هديتك')
            ->assertJsonPath('data.secondary_action_label_ar', 'أكمل التصفح')
            ->assertJsonPath('data.coins', 137);

        self::assertSame($before, $template->fresh()->getAttributes());
        $this->assertDatabaseHas('reward_rules', ['event_key' => 'welcome_bonus', 'coins_amount' => 137]);
    }

    public function test_welcome_edit_without_submitted_system_key_keeps_the_locked_journey(): void
    {
        $template = $this->welcome();
        $input = $this->input($template);
        unset($input['system_key']);
        app(AdminNotificationTemplateAuthoringService::class)->update(
            (int) $template->id, $input, NotificationTemplateEditorVersion::for($template), null, false
        );
        self::assertSame('guest_registration_prompt', $template->fresh()->system_key);
        self::assertSame('guest_prompt', $template->fresh()->surface);
    }

    public function test_writer_uses_persisted_system_identity_not_the_submitted_key(): void
    {
        $writer = app(AdminNotificationTemplateAuthoringService::class);
        $welcome = $this->welcome();
        $writer->update((int) $welcome->id, [
            ...$this->input($welcome), 'system_key' => 'new_course',
            'surface' => 'retention', 'cooldown_hours' => 72, 'is_dismissible' => false,
            'link' => '/wallet',
        ], NotificationTemplateEditorVersion::for($welcome), null, false);
        self::assertSame('guest_registration_prompt', $welcome->fresh()->system_key);
        self::assertSame('guest_prompt', $welcome->fresh()->surface);
        self::assertSame(0, $welcome->fresh()->cooldown_hours);
        self::assertTrue($welcome->fresh()->is_dismissible);

        $other = AdminNotification::query()->where('system_key', 'coin_offer')->firstOrFail();
        $writer->update((int) $other->id, [
            ...$this->input($other), 'system_key' => 'guest_registration_prompt',
            'surface' => 'retention', 'cooldown_hours' => 48, 'priority' => 77,
            'is_dismissible' => false, 'link' => '/wallet', 'description_ar' => 'رسالة المهمة',
        ], NotificationTemplateEditorVersion::for($other), null, false);
        self::assertSame('coin_offer', $other->fresh()->system_key);
        self::assertSame('retention', $other->fresh()->surface);
        self::assertSame(48, $other->fresh()->cooldown_hours);
        self::assertSame(77, $other->fresh()->priority);
        self::assertFalse($other->fresh()->is_dismissible);
        self::assertSame('rokn://wallet', $other->fresh()->link);
    }

    private function welcome(): AdminNotification
    {
        return AdminNotification::query()->where('system_key', 'guest_registration_prompt')->firstOrFail();
    }

    private function input(AdminNotification $template): array
    {
        return [
            'system_key' => $template->system_key, 'surface' => 'guest_prompt',
            'title_ar' => 'عنوان الترحيب المعدل', 'description_ar' => '',
            'action_label_ar' => 'تسجيل الدخول', 'secondary_action_label_ar' => 'تابع كزائر',
            'is_active' => true, 'editor_version' => NotificationTemplateEditorVersion::for($template),
        ];
    }
}
