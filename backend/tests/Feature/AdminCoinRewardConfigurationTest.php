<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CoinEarningMethod;
use App\Models\RewardRule;
use App\Models\Setting;
use App\Models\User;
use App\Services\WalletQueryService;
use App\Support\RewardConfigurationVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Filament\Facades\Filament;
use Livewire\Livewire;
use App\Filament\Pages\RewardSettings;
use App\Filament\Resources\CoinEarningMethodResource\Pages\EditCoinEarningMethod;
use App\Filament\Resources\RewardRuleResource\Pages\EditRewardRule;
use Tests\TestCase;

final class AdminCoinRewardConfigurationTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $this->actingAs(User::query()->forceCreate(['name_ar' => 'مدير', 'role' => 'admin', 'active' => true]), 'web');
    }

    public function test_rewards_help_is_separate_from_legacy_copy_and_invalidates_the_projection(): void
    {
        $setting = Setting::query()->firstOrCreate([]);
        $setting->forceFill(['how_to_use_coins_ar' => 'نص النسخة السابقة'])->save();
        $user = User::query()->forceCreate(['name' => 'Rewards test', 'email' => 'rewards-help@example.test', 'role' => 'client', 'active' => true, 'wallet_coins' => 0, 'wallet_purchased_coins' => 0, 'wallet_reward_coins' => 0]);
        $wallet = app(WalletQueryService::class);
        $wallet->summary($user);
        $this->saveForm(RewardSettings::class, ['rewards_help_ar' => 'خصمك يظهر قبل الدفع']);
        self::assertSame('خصمك يظهر قبل الدفع', $setting->fresh()->rewards_help_ar);
        self::assertSame('نص النسخة السابقة', $setting->fresh()->how_to_use_coins_ar);
        self::assertSame('خصمك يظهر قبل الدفع', $wallet->summary($user)['rewards']['help']);
    }

    public function test_reward_editor_ignores_the_retired_fixed_course_cap(): void
    {
        $setting = Setting::query()->create(['recommended_social_provider' => 'google']);
        $page = Livewire::test(RewardSettings::class)
            ->assertDontSee('السقف القديم بالعملات وليس بالنسبة');
        $setting->forceFill(['max_reward_contribution_per_course' => 5])->save();

        $page->fillForm(['reward_balance_cap' => 1500])->call('save')->assertHasNoFormErrors();

        $setting->refresh();
        self::assertSame(1500, $setting->reward_balance_cap);
        self::assertSame(5, (int) $setting->getRawOriginal('max_reward_contribution_per_course'));
    }

    public function test_reward_editor_and_wallet_read_the_shared_default_help(): void
    {
        $arabic = "شرح الرصيد\nيظهر الخصم قبل الدفع";
        $english = "Reward balance\nSee your discount before payment";
        config([
            'learner_contracts.reward_wallet_help.ar' => $arabic,
            'learner_contracts.reward_wallet_help.en' => $english,
        ]);
        $setting = Setting::query()->firstOrCreate([]);
        Livewire::test(RewardSettings::class)->assertFormSet([
            'rewards_help_ar' => $arabic,
            'rewards_help_en' => $english,
        ]);
        $user = User::query()->forceCreate(['name' => 'Reward help', 'role' => 'client', 'active' => true]);
        $this->actingAs($user, 'api')->getJson('/api/v1/wallet', ['locale' => 'ar'])
            ->assertOk()->assertJsonPath('data.rewards.help', $arabic);
        $this->getJson('/api/v1/wallet', ['locale' => 'en'])
            ->assertOk()->assertJsonPath('data.rewards.help', $english);
        self::assertNull($setting->fresh()->rewards_help_ar);
        self::assertNull($setting->fresh()->rewards_help_en);
    }

    public function test_rewards_help_rejects_long_copy(): void
    {
        $setting = Setting::query()->firstOrCreate([]);
        $this->expectException(ValidationException::class);
        $this->saveForm(RewardSettings::class, ['rewards_help_ar' => str_repeat('أ', 601)]);
    }

    public function test_active_reward_cannot_save_a_positive_cap_smaller_than_one_payout(): void
    {
        $rule = $this->rule('course_completed', 200, 400);

        try {
            $this->saveForm(EditRewardRule::class, [
                    'coins_amount' => 200,
                    'rolling_30_day_cap' => 100,
                ], $rule->id);
            self::fail('An active reward must not save a cap that can never fund one payout.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('rolling_30_day_cap', $exception->errors());
        }

        self::assertSame(400, $rule->fresh()->rolling_30_day_cap);
    }

    public function test_inactive_draft_and_zero_cap_remain_explicit_disable_paths(): void
    {
        $rule = $this->rule('course_completed', 200, 400);

        $this->saveForm(EditRewardRule::class, [
                'is_active' => '0',
                'rolling_30_day_cap' => '',
            ], $rule->id);
        self::assertFalse($rule->fresh()->is_active);
        self::assertNull($rule->fresh()->rolling_30_day_cap);

        $rule->forceFill(['is_active' => true])->save();
        $this->saveForm(EditRewardRule::class, [
                'is_active' => '1',
                'rolling_30_day_cap' => 0,
            ], $rule->id);
        self::assertTrue($rule->fresh()->is_active);
        self::assertSame(0, $rule->fresh()->rolling_30_day_cap);
    }

    public function test_event_irrelevant_values_are_normalized_instead_of_becoming_dead_configuration(): void
    {
        $rule = $this->rule('daily_checkin', 20, 200);

        $this->saveForm(EditRewardRule::class, ['daily_cap' => 999], $rule->id);

        $rule->refresh();
        self::assertSame(1, $rule->interval_count);
        self::assertNull($rule->daily_cap);
    }

    public function test_study_positive_daily_cap_must_fund_one_reward(): void
    {
        $rule = $this->rule('study_session', 20, 200);
        $rule->forceFill(['daily_cap' => 40, 'interval_count' => 5])->save();

        try {
            $this->saveForm(EditRewardRule::class, [
                    'interval_count' => 5,
                    'daily_cap' => 10,
                ], $rule->id);
            self::fail('A study cap below one indivisible reward must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('daily_cap', $exception->errors());
        }
    }

    public function test_streak_interval_cannot_save_the_runtime_impossible_one_day_value(): void
    {
        $rule = $this->rule('streak_milestone', 20, 200);
        $rule->forceFill(['interval_count' => 7])->save();

        try {
            $this->saveForm(EditRewardRule::class, ['interval_count' => 1], $rule->id);
            self::fail('The dashboard must match the runtime two-day minimum.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('interval_count', $exception->errors());
        }

        self::assertSame(7, $rule->fresh()->interval_count);
    }

    public function test_active_coin_task_must_fit_the_positive_reward_balance_cap(): void
    {
        $setting = Setting::query()->firstOrCreate([]);
        $setting->forceFill(['reward_balance_cap' => 100])->save();
        $method = CoinEarningMethod::query()->create([
            'title_ar' => 'مهمة داخلية',
            'title_en' => 'Internal task',
            'coins_amount' => 50,
            'action_key' => 'internal_task_contract',
            'requires_external_visit' => false,
            'verification_delay_seconds' => 0,
            'sort_order' => 10,
            'is_active' => true,
            'is_repeatable' => false,
        ]);

        try {
            $this->saveForm(EditCoinEarningMethod::class, ['coins_amount' => 150], $method->id);
            self::fail('An active task must not promise more than its wallet can credit.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('coins_amount', $exception->errors());
        }
        self::assertSame(50, $method->fresh()->coins_amount);

        $this->saveForm(EditCoinEarningMethod::class, [
                'coins_amount' => 150,
                'is_active' => '0',
            ], $method->id);
        self::assertFalse($method->fresh()->is_active);
        self::assertSame(150, $method->fresh()->coins_amount);
    }

    public function test_settings_reject_oversized_text_and_an_unpayable_active_welcome_offer(): void
    {
        $setting = Setting::query()->firstOrCreate([]);
        $setting->forceFill([
            'reward_balance_cap' => 1200,
            'recommended_social_provider' => 'google',
            'recommended_provider_bonus_coins' => 0,
        ])->save();
        $welcome = $this->rule('welcome_bonus', 20, null);

        try {
            $this->saveForm(RewardSettings::class, [
                'how_to_use_coins_ar' => str_repeat('أ', 12001),
            ]);
            self::fail('The dashboard must reject copy that cannot fit its TEXT column.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('how_to_use_coins_ar', $exception->errors());
        }

        try {
            $this->saveForm(RewardSettings::class, [
                'reward_balance_cap' => 25,
                'recommended_provider_bonus_coins' => 9,
            ]);
            self::fail('The recommended welcome offer must fit the configured reward balance cap.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('recommended_provider_bonus_coins', $exception->errors());
        }

        self::assertSame(1200, $setting->fresh()->reward_balance_cap);
        self::assertSame(20, $welcome->fresh()->coins_amount);
    }

    public function test_settings_cannot_lower_a_positive_cap_below_an_active_task(): void
    {
        RewardRule::query()->update(['is_active' => false]);
        CoinEarningMethod::query()->where('action_key', 'register')->update(['is_active' => false]);
        $setting = Setting::query()->firstOrCreate([]);
        $setting->forceFill([
            'reward_balance_cap' => 1200,
            'recommended_social_provider' => 'google',
            'recommended_provider_bonus_coins' => 0,
        ])->save();
        CoinEarningMethod::query()->create([
            'title_ar' => 'تابع ركن',
            'title_en' => 'Follow Rokn',
            'coins_amount' => 50,
            'action_key' => 'settings_cap_task',
            'requires_external_visit' => false,
            'verification_delay_seconds' => 0,
            'sort_order' => 10,
            'is_active' => true,
            'is_repeatable' => false,
        ]);

        try {
            $this->saveForm(RewardSettings::class, [
                'reward_balance_cap' => 40,
            ]);
            self::fail('A settings save must not strand an active task above the new cap.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('reward_balance_cap', $exception->errors());
            self::assertStringContainsString('تابع ركن', $exception->errors()['reward_balance_cap'][0]);
        }

        self::assertSame(1200, $setting->fresh()->reward_balance_cap);
    }

    public function test_task_edits_preserve_omitted_settings_and_accept_explicit_zeroes(): void
    {
        $method = CoinEarningMethod::query()->create([
            'title_ar' => 'زيارة', 'title_en' => 'Visit', 'action_key' => 'visit_source',
            'coins_amount' => 10, 'campaign_key' => 'summer', 'requires_external_visit' => true,
            'verification_delay_seconds' => 12, 'sort_order' => 7, 'is_active' => false,
        ]);
        $edit = function (array $changes) use ($method): void {
            $payload = $changes + [
                'title_ar' => 'زيارة الموقع', 'title_en' => 'Visit site', 'action_key' => $method->action_key,
                'coins_amount' => 10, 'editor_version' => RewardConfigurationVersion::method($method),
            ];
            unset($payload['editor_version']);
            $this->saveForm(EditCoinEarningMethod::class, $payload, $method->id);
            $method->refresh();
        };
        $edit([]);
        self::assertSame('زيارة الموقع', $method->title_ar);
        self::assertTrue($method->requires_external_visit);
        self::assertSame(12, $method->verification_delay_seconds);
        self::assertSame(7, $method->sort_order);
        self::assertSame('summer', $method->campaign_key);
        $edit(['requires_external_visit' => false, 'verification_delay_seconds' => 0, 'sort_order' => 0, 'campaign_key' => null]);
        self::assertFalse($method->requires_external_visit);
        self::assertSame(0, $method->verification_delay_seconds);
        self::assertSame(0, $method->sort_order);
        self::assertNull($method->campaign_key);
    }

    public function test_rule_edit_keeps_its_interval_caps_and_order_when_omitted(): void
    {
        $rule = $this->rule('study_session', 10, 100);
        $rule->update(['interval_count' => 5, 'daily_cap' => 20]);
        $this->saveForm(EditRewardRule::class, ['title_ar' => 'دراسة'], $rule->id);
        $rule->refresh();
        self::assertTrue($rule->is_active);
        self::assertSame([5, 20, 100, 10], [$rule->interval_count, $rule->daily_cap, $rule->rolling_30_day_cap, $rule->sort_order]);
    }

    private function saveForm(string $page, array $changes, ?int $id = null): void
    {
        $form = Livewire::test($page, $id ? ['record' => $id] : [])->fillForm($changes)->call('save');
        $errors = $form->instance()->getErrorBag()->getMessages();
        if ($errors !== []) {
            $fields = [];
            foreach ($errors as $field => $messages) {
                $fields[str_starts_with($field, 'data.') ? substr($field, 5) : $field] = $messages;
            }
            throw ValidationException::withMessages($fields);
        }
    }

    private function rule(string $event, int $amount, ?int $rollingCap): RewardRule
    {
        return RewardRule::query()->updateOrCreate(['event_key' => $event], [
            'title_ar' => $event,
            'title_en' => null,
            'coins_amount' => $amount,
            'interval_count' => 1,
            'daily_cap' => null,
            'rolling_30_day_cap' => $rollingCap,
            'is_active' => true,
            'sort_order' => 10,
        ]);
    }
}
