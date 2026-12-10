<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendUserPushNotification;
use App\Jobs\SendWhatsAppMessage;
use App\Models\CoinEarningMethod;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Project;
use App\Models\RewardRule;
use App\Models\Setting;
use App\Models\StudentNotification;
use App\Models\User;
use App\Services\WelcomeRewardOfferService;
use App\Services\WelcomeRewardService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class EngagementExperienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendUserPushNotification::class, SendWhatsAppMessage::class]);
        // The production task is intentionally hidden when its integration is
        // disabled. This suite exercises the enabled integration contract.
        config()->set('whatsapp.enabled', true);
        config()->set('whatsapp.linking.bot_phone', '201001234567');
        config()->set('whatsapp.linking.webhook_secret', 'engagement-test-webhook-secret');
        config()->set('whatsapp.whatspie.api_key', '');
    }

    public function test_guest_prompt_is_dashboard_driven_and_resolves_the_real_welcome_amount(): void
    {
        RewardRule::query()->where('event_key', 'welcome_bonus')->update(['coins_amount' => 27]);

        $this->getJson('/api/v1/engagement/messages/guest_registration_prompt')
            ->assertOk()
            ->assertJsonPath('data.key', 'guest_registration_prompt')
            ->assertJsonPath('data.coins', 27)
            ->assertJsonPath('data.dismissible', true)
            ->assertJsonFragment(['action_label_ar' => 'تسجيل الدخول']);
    }

    public function test_compact_welcome_copy_keeps_its_amount_separate_from_text(): void
    {
        RewardRule::query()->where('event_key', 'welcome_bonus')->update(['coins_amount' => 83]);
        $this->getJson('/api/v1/engagement/messages/guest_registration_prompt')
            ->assertOk()
            ->assertJsonPath('data.title_ar', 'حصلت على هدية ترحيبية')
            ->assertJsonPath('data.description_ar', '')
            ->assertJsonPath('data.coins', 83)
            ->assertJsonPath('data.secondary_action_label_ar', 'تابع كزائر');
    }

    public function test_inbound_whatsapp_message_verifies_the_number_and_credits_only_once(): void
    {
        $user = $this->student('whatsapp-student@rokn.test');
        $token = $user->generateApiToken();
        $method = CoinEarningMethod::query()->where('action_key', 'link_whatsapp')->firstOrFail();

        $start = $this->withToken($token)
            ->postJson('/api/v1/coin-earning-methods/'.$method->id.'/start')
            ->assertOk()
            ->assertJsonPath('data.task_state', 'started');
        $actionUrl = (string) $start->json('data.action_url');
        self::assertStringStartsWith('https://wa.me/201001234567?text=', $actionUrl);
        parse_str((string) parse_url($actionUrl, PHP_URL_QUERY), $query);
        $message = (string) ($query['text'] ?? '');
        self::assertStringContainsString('ROKN_LINK_', $message);
        $this->assertDatabaseMissing('user_whatsapp_connections', ['user_id' => $user->id]);

        // Whatspie v1 posts the message body at the root and lets the webhook
        // URL carry the shared token. Exercise that production contract here;
        // the header and nested payload variants remain backwards compatible.
        $first = $this->postJson('/api/v1/whatsapp/webhook?token=engagement-test-webhook-secret', [
            'from' => '201012345678',
            'message' => $message,
            'message_id' => 'whatspie-message-1',
        ])->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('already_claimed', false);
        self::assertSame((int) $method->coins_amount, (int) $first->json('coins_added'));
        Queue::assertPushed(SendWhatsAppMessage::class);

        $this->postJson('/api/v1/whatsapp/webhook?token=engagement-test-webhook-secret', [
            'from' => '201012345678',
            'message' => $message,
            'message_id' => 'whatspie-message-1',
        ])->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('already_claimed', true)
            ->assertJsonPath('coins_added', 0);

        $this->assertDatabaseCount('user_coin_earnings', 1);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseHas('user_whatsapp_connections', [
            'user_id' => $user->id,
            'phone_e164' => '+201012345678',
            'ownership_verified' => true,
            'marketing_opt_in' => false,
        ]);
        $this->withToken($token)
            ->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.recent_transactions.0.category', 'task_reward')
            ->assertJsonPath('data.recent_transactions.0.label_ar', 'مكافأة مهمة');
    }

    public function test_whatsapp_webhook_rejects_requests_without_the_shared_secret(): void
    {
        $this->postJson('/api/v1/whatsapp/webhook', [
            'sender' => '201012345678',
            'message' => ['text' => 'ROKN_LINK_'.str_repeat('a', 48)],
        ])->assertUnauthorized();
    }

    public function test_recommended_provider_bonus_is_added_to_the_same_one_time_welcome_credit(): void
    {
        $settings = Setting::query()->firstOrCreate([]);
        $settings->update([
            'recommended_social_provider' => 'google',
            'recommended_provider_bonus_coins' => 9,
        ]);
        RewardRule::query()->where('event_key', 'welcome_bonus')->update(['coins_amount' => 20]);
        $user = $this->student('google-student@rokn.test', 'google');
        $user->forceFill([
            'wallet_coins' => 0,
            'wallet_reward_coins' => 0,
            'wallet_purchased_coins' => 0,
        ])->save();

        self::assertSame(29, app(WelcomeRewardService::class)->grant($user, 'google'));
        self::assertSame(29, (int) $user->fresh()->wallet_reward_coins);
        self::assertSame(0, app(WelcomeRewardService::class)->grant($user, 'google'));
    }

    public function test_login_offer_refreshes_after_settings_save_and_matches_the_actual_grant(): void
    {
        config()->set([
            'social_auth.providers' => ['google'],
            'services.google.client_id' => 'configured',
            'services.google.client_secret' => 'configured',
        ]);
        $settings = Setting::query()->firstOrCreate([]);
        $settings->update([
            'reward_balance_cap' => 1200,
            'recommended_social_provider' => 'google',
            'recommended_provider_bonus_coins' => 9,
        ]);
        RewardRule::query()->where('event_key', 'welcome_bonus')->update(['coins_amount' => 20]);

        $this->getJson('/api/v1/auth-methods')
            ->assertOk()
            ->assertJsonPath('data.recommended_provider_total_coins', 29);

        // This is the model save performed by the dashboard settings action.
        $settings->refresh()->update(['recommended_provider_bonus_coins' => 19]);
        $promised = (int) $this->getJson('/api/v1/auth-methods')
            ->assertOk()
            ->assertJsonPath('data.recommended_provider_total_coins', 39)
            ->json('data.recommended_provider_total_coins');

        $user = $this->student('fresh-offer-google@rokn.test', 'google');
        $granted = app(WelcomeRewardService::class)->grant($user, 'google');

        self::assertSame($promised, $granted);
        self::assertSame($promised, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_login_offer_refreshes_after_welcome_rule_model_save_and_matches_the_actual_grant(): void
    {
        config()->set([
            'social_auth.providers' => ['google'],
            'services.google.client_id' => 'configured',
            'services.google.client_secret' => 'configured',
        ]);
        Setting::query()->firstOrCreate([])->update([
            'reward_balance_cap' => 1200,
            'recommended_social_provider' => 'google',
            'recommended_provider_bonus_coins' => 9,
        ]);
        $welcomeRule = RewardRule::query()->where('event_key', 'welcome_bonus')->firstOrFail();
        $welcomeRule->coins_amount = 20;
        $welcomeRule->save();

        $this->getJson('/api/v1/auth-methods')
            ->assertOk()
            ->assertJsonPath('data.recommended_provider_total_coins', 29);

        // Dashboard reward-rule updates use Eloquent saves, whose model event
        // invalidates both the canonical rule cache and login discovery cache.
        $welcomeRule->refresh();
        $welcomeRule->coins_amount = 30;
        $welcomeRule->save();
        $promised = (int) $this->getJson('/api/v1/auth-methods')
            ->assertOk()
            ->assertJsonPath('data.welcome_bonus_coins', 30)
            ->assertJsonPath('data.recommended_provider_total_coins', 39)
            ->json('data.recommended_provider_total_coins');

        $user = $this->student('fresh-rule-google@rokn.test', 'google');
        $granted = app(WelcomeRewardService::class)->grant($user, 'google');

        self::assertSame($promised, $granted);
        self::assertSame($promised, (int) $user->fresh()->wallet_reward_coins);
    }

    public function test_login_offer_refreshes_when_the_recommended_available_provider_changes(): void
    {
        config()->set([
            'social_auth.providers' => ['google', 'facebook'],
            'services.google.client_id' => 'configured',
            'services.google.client_secret' => 'configured',
            'services.facebook.client_id' => 'configured',
            'services.facebook.client_secret' => 'configured',
            'services.facebook.graph_version' => 'v23.0',
        ]);
        $settings = Setting::query()->firstOrCreate([]);
        $settings->update([
            'reward_balance_cap' => 1200,
            'recommended_social_provider' => 'google',
            'recommended_provider_bonus_coins' => 9,
        ]);
        RewardRule::query()->where('event_key', 'welcome_bonus')->update(['coins_amount' => 20]);

        $this->getJson('/api/v1/auth-methods')
            ->assertOk()
            ->assertJsonPath('data.recommended_provider', 'google')
            ->assertJsonPath('data.recommended_provider_total_coins', 29);

        $settings->refresh()->update(['recommended_social_provider' => 'facebook']);
        $promised = (int) $this->getJson('/api/v1/auth-methods')
            ->assertOk()
            ->assertJsonPath('data.providers.0', 'google')
            ->assertJsonPath('data.providers.1', 'facebook')
            ->assertJsonPath('data.recommended_provider', 'facebook')
            ->assertJsonPath('data.welcome_bonus_coins', 20)
            ->assertJsonPath('data.recommended_provider_bonus_coins', 9)
            ->assertJsonPath('data.recommended_provider_total_coins', 29)
            ->json('data.recommended_provider_total_coins');

        $facebookUser = $this->student('fresh-offer-facebook@rokn.test', 'facebook');
        self::assertSame(
            $promised,
            app(WelcomeRewardService::class)->grant($facebookUser, 'facebook')
        );
        self::assertSame($promised, (int) $facebookUser->fresh()->wallet_reward_coins);

        $googleUser = $this->student('base-offer-google@rokn.test', 'google');
        self::assertSame(20, app(WelcomeRewardService::class)->grant($googleUser, 'google'));
        self::assertSame(20, (int) $googleUser->fresh()->wallet_reward_coins);
    }

    public function test_welcome_offer_is_not_promised_or_consumed_when_it_exceeds_the_wallet_cap(): void
    {
        $settings = Setting::query()->firstOrCreate([]);
        $settings->update([
            'reward_balance_cap' => 25,
            'recommended_social_provider' => 'google',
            'recommended_provider_bonus_coins' => 9,
        ]);
        RewardRule::query()->where('event_key', 'welcome_bonus')->update(['coins_amount' => 20]);
        config(['social_auth.providers' => ['google'], 'services.google.client_id' => 'test-client',
            'services.google.client_secret' => 'test-client-value']);
        $this->getJson('/api/v1/auth-methods')->assertOk()
            ->assertJsonPath('data.recommended_provider', 'google')
            ->assertJsonPath('data.welcome_bonus_coins', 0)
            ->assertJsonPath('data.recommended_provider_total_coins', 0);
        $this->getJson('/api/v1/engagement/messages/guest_registration_prompt')
            ->assertOk()->assertJsonPath('data.coins', 0);
        $settings->update(['reward_balance_cap' => 29]);
        $this->getJson('/api/v1/engagement/messages/guest_registration_prompt')
            ->assertOk()->assertJsonPath('data.coins', 20);
        $settings->update(['reward_balance_cap' => 25]);
        $user = $this->student('capped-google-student@rokn.test', 'google');
        $user->forceFill([
            'wallet_coins' => 0,
            'wallet_reward_coins' => 0,
            'wallet_purchased_coins' => 0,
        ])->save();

        self::assertSame(20, app(WelcomeRewardOfferService::class)->amountForProvider());
        self::assertSame(0, app(WelcomeRewardOfferService::class)->amountForProvider('google'));
        self::assertSame(0, app(WelcomeRewardService::class)->grant($user, 'google'));
        $this->assertDatabaseMissing('wallet_transactions', [
            'user_id' => $user->id,
            'category' => 'welcome_bonus',
        ]);
    }

    public function test_next_reward_message_returns_only_one_eligible_unclaimed_task(): void
    {
        $user = $this->student('one-offer@rokn.test');
        $token = $user->generateApiToken();

        $response = $this->withToken($token)->getJson('/api/v1/engagement/next')
            ->assertOk()
            ->assertJsonPath('data.key', 'coin_offer');

        self::assertNotEmpty($response->json('data.task_id'));
        self::assertStringStartsWith('coin-offer:', (string) $response->json('data.campaign_key'));
        self::assertIsArray($response->json('data'));
    }

    public function test_wallet_and_next_offer_share_dashboard_order_and_skip_broken_legacy_tasks(): void
    {
        $user = $this->student('ordered-wallet-tasks@rokn.test');
        $token = $user->generateApiToken();
        $preferred = CoinEarningMethod::query()->create([
            'title_ar' => 'المهمة الأولى',
            'title_en' => 'First task',
            'coins_amount' => 10,
            'action_key' => 'ordered_internal_task',
            'requires_external_visit' => false,
            'verification_delay_seconds' => 0,
            'sort_order' => 0,
            'is_active' => true,
            'is_repeatable' => false,
        ]);
        $broken = CoinEarningMethod::query()->create([
            'title_ar' => 'إعداد قديم غير مكتمل',
            'title_en' => 'Broken legacy task',
            'coins_amount' => 0,
            'action_key' => null,
            'requires_external_visit' => false,
            'verification_delay_seconds' => 0,
            'sort_order' => 0,
            'is_active' => true,
            'is_repeatable' => false,
        ]);

        $wallet = $this->withToken($token)
            ->getJson('/api/v1/coin-earning-methods')
            ->assertOk();
        $taskIds = collect($wallet->json('data'))->pluck('id')->map('intval')->all();
        self::assertSame((int) $preferred->id, $taskIds[0]);
        self::assertNotContains((int) $broken->id, $taskIds);

        $this->withToken($token)
            ->getJson('/api/v1/engagement/next')
            ->assertOk()
            ->assertJsonPath('data.task_id', (string) $preferred->id);
    }

    public static function malformedTaskIdentities(): array
    {
        return [
            'blank action in wallet' => ['   ', 'wallet'],
            'historical welcome action in wallet' => [' welcome_bonus ', 'wallet'],
            'blank action in offer' => ['   ', 'offer'],
            'historical welcome action in offer' => [' welcome_bonus ', 'offer'],
        ];
    }

    #[DataProvider('malformedTaskIdentities')]
    public function test_a_legacy_action_identity_cannot_be_offered_as_a_task(string $actionKey, string $surface): void
    {
        $student = $this->student('malformed-task@rokn.test');
        $token = $student->generateApiToken();
        $fields = [
            'title_ar' => 'مهمة من المحفظة',
            'title_en' => 'Wallet task',
            'coins_amount' => 7,
            'is_active' => true,
            'requires_external_visit' => false,
        ];
        $malformed = CoinEarningMethod::query()->create([
            ...$fields, 'action_key' => $actionKey, 'sort_order' => 0,
        ]);
        $available = CoinEarningMethod::query()->create([
            ...$fields, 'action_key' => 'available_task', 'sort_order' => 1,
        ]);

        if ($surface === 'wallet') {
            $this->withToken($token)->getJson('/api/v1/coin-earning-methods')
                ->assertOk()
                ->assertJsonMissing(['id' => $malformed->id])
                ->assertJsonFragment(['id' => $available->id, 'task_state' => 'available']);
        } else {
            $this->withToken($token)->getJson('/api/v1/engagement/next')
                ->assertOk()
                ->assertJsonPath('data.task_id', (string) $available->id);
        }
        $this->withToken($token)->postJson('/api/v1/coin-earning-methods/'.$malformed->id.'/start')
            ->assertNotFound();
        $this->withToken($token)->postJson('/api/v1/claim-coins', ['method_id' => $malformed->id])
            ->assertNotFound();
    }

    public function test_next_offer_only_promises_a_task_that_fits_the_remaining_reward_room(): void
    {
        $user = $this->student('reward-room-offer@rokn.test');
        $token = $user->generateApiToken();
        Setting::query()->firstOrCreate([])->forceFill(['reward_balance_cap' => 15])->save();
        // Earlier in dashboard order, but larger than the remaining room.
        CoinEarningMethod::query()->create([
            'title_ar' => 'مهمة أكبر من المتاح',
            'title_en' => 'Too large',
            'coins_amount' => 20,
            'action_key' => 'room_too_large',
            'requires_external_visit' => false,
            'verification_delay_seconds' => 0,
            'sort_order' => -2,
            'is_active' => true,
            'is_repeatable' => false,
        ]);
        $fits = CoinEarningMethod::query()->create([
            'title_ar' => 'مهمة مناسبة',
            'title_en' => 'Fits',
            'coins_amount' => 10,
            'action_key' => 'room_fits',
            'requires_external_visit' => false,
            'verification_delay_seconds' => 0,
            'sort_order' => -1,
            'is_active' => true,
            'is_repeatable' => false,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/engagement/next')
            ->assertOk()
            ->assertJsonPath('data.task_id', (string) $fits->id);

        // Once the reward bucket has less room than any task, no offer is made.
        Setting::query()->firstOrFail()->forceFill(['reward_balance_cap' => 5])->save();
        $this->withToken($token)
            ->getJson('/api/v1/engagement/next')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('message', 'لا توجد رسالة الآن');
    }

    public function test_task_audit_receipt_is_unique_per_user_and_method(): void
    {
        $user = $this->student('unique-task-receipt@rokn.test');
        $method = CoinEarningMethod::query()->where('action_key', 'link_whatsapp')->firstOrFail();
        DB::table('user_coin_earnings')->insert([
            'user_id' => $user->id,
            'coin_earning_method_id' => $method->id,
            'amount' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::table('user_coin_earnings')->insert([
                'user_id' => $user->id,
                'coin_earning_method_id' => $method->id,
                'amount' => 50,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            self::fail('A one-time reward must have one audit receipt.');
        } catch (QueryException) {
            self::assertSame(1, DB::table('user_coin_earnings')->count());
        }
    }

    public function test_reward_tasks_never_expose_the_external_visit_claim_mechanism(): void
    {
        $user = $this->student('wallet-copy@rokn.test');
        $token = $user->generateApiToken();
        CoinEarningMethod::query()->create([
            'title_ar' => 'افتح الصفحة ثم عد للمطالبة',
            'title_en' => 'Open then return to claim',
            'coins_amount' => 75,
            'action_key' => 'demo_instagram',
            'action_url' => 'https://instagram.com/rokn.app',
            'requires_external_visit' => true,
            'verification_delay_seconds' => 60,
            'is_active' => true,
            'is_repeatable' => false,
        ]);

        $response = $this->withToken($token)->getJson('/api/v1/coin-earning-methods')
            ->assertOk();
        $task = collect($response->json('data'))
            ->firstWhere('action_key', 'demo_instagram');

        self::assertIsArray($task);
        self::assertSame('تابعنا على إنستجرام', $task['title_ar']);
        self::assertSame('Follow us on Instagram', $task['title_en']);
        self::assertStringNotContainsString('عد', $task['title_ar']);
        self::assertStringNotContainsString('مطالبة', $task['title_ar']);
        self::assertArrayNotHasKey('claim_available_at', $task);

        $start = $this->withToken($token)
            ->postJson('/api/v1/coin-earning-methods/'.$task['id'].'/start')
            ->assertOk()
            ->assertJsonPath('data.task_state', 'started');
        self::assertSame('المهمة جاهزة', $start->json('message'));
        self::assertArrayNotHasKey('claim_available_at', (array) $start->json('data'));

        $claim = $this->withToken($token)
            ->postJson('/api/v1/claim-coins', ['method_id' => $task['id']])
            ->assertStatus(409)
            ->assertJsonPath('code', 'claim_not_ready');
        self::assertSame('لم تكتمل المهمة بعد', $claim->json('message'));
    }

    public function test_learning_nudge_respects_the_shared_retention_cooldown(): void
    {
        $student = $this->student('retention-cooldown@rokn.test');
        $student->forceFill([
            'notifications_status' => true,
            'marketing_notifications_enabled' => true,
        ])->save();
        $course = Course::query()->forceCreate([
            'tenant_id' => 1,
            'name_ar' => 'كورس الاستمرارية',
            'name_en' => 'Retention course',
            'is_coming_soon' => false,
            'is_catalog_visible' => true,
        ]);
        $project = Project::query()->forceCreate([
            'requirements_text_ar' => 'مشروع تجريبي',
        ]);
        $module = CourseModule::query()->forceCreate([
            'course_id' => $course->id,
            'title_ar' => 'الوحدة الأولى',
            'order' => 1,
        ]);
        CourseSection::query()->forceCreate([
            'course_id' => $course->id,
            'module_id' => $module->id,
            'sectionable_type' => Project::class,
            'sectionable_id' => $project->id,
            'section_type' => 'project',
            'order' => 1,
        ]);
        CourseEnrollment::query()->forceCreate([
            'tenant_id' => 1,
            'user_id' => $student->id,
            'course_id' => $course->id,
            'is_active' => true,
            'access_granted_at' => now()->subDay(),
            'enrolled_at' => now()->subDay(),
        ]);
        StudentNotification::query()->create([
            'user_id' => $student->id,
            'delivery_key' => 'admin-continue-course:recent',
            'notification_type' => 'continue_course',
            'title_ar' => 'أكمل من مكانك',
            'title_en' => 'Continue learning',
            'message_ar' => 'الكورس في انتظارك',
            'message_en' => 'Your course is waiting',
            'is_read' => false,
        ]);

        $this->artisan('learning:send-nudges')->assertSuccessful();

        self::assertSame(0, StudentNotification::query()
            ->where('user_id', $student->id)
            ->where('notification_type', 'learning_nudge')
            ->count());
    }

    private function student(string $email, string $provider = 'google'): User
    {
        return User::query()->forceCreate([
            'name' => 'Engagement Student',
            'name_ar' => 'طالب التفاعل',
            'name_en' => 'Engagement Student',
            'email' => $email,
            'role' => 'client',
            'active' => true,

            'wallet_coins' => 0,
            'wallet_purchased_coins' => 0,
            'wallet_reward_coins' => 0,
        ]);
    }
}
