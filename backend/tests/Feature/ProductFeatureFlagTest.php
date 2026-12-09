<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminMfa;
use App\Models\ProductFeatureFlag;
use App\Models\User;
use App\Services\ProductFeatureFlagService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;
use App\Filament\Pages\ProductFeatureSwitches;
use Filament\Facades\Filament;
use Livewire\Livewire;

final class ProductFeatureFlagTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_preserve_learning_without_exposing_control_plane_metadata(): void
    {
        $service = app(ProductFeatureFlagService::class);

        self::assertTrue($service->enabled('playback', 1));
        self::assertTrue($service->enabled('checkout', 1));
        $snapshot = $service->clientSnapshot(45);
        self::assertTrue($snapshot['flags']['playback']);
        self::assertArrayNotHasKey('safe_defaults', $snapshot);
        self::assertArrayNotHasKey('capabilities', $snapshot);
    }

    public function test_disabled_and_expired_flags_fail_closed(): void
    {
        ProductFeatureFlag::query()->create([
            'key' => 'checkout',
            'enabled' => false,
            'rollout_percentage' => 100,
            'owner' => 'payments',
            'reason' => 'provider incident',
        ]);
        ProductFeatureFlag::query()->create([
            'key' => 'ai_chat',
            'enabled' => true,
            'rollout_percentage' => 100,
            'owner' => 'learning',
            'reason' => 'expired experiment',
            'expires_at' => now()->subMinute(),
        ]);

        $service = app(ProductFeatureFlagService::class);
        self::assertFalse($service->enabled('checkout', 42));
        self::assertFalse($service->enabled('ai_chat', 42));
    }

    public function test_public_snapshot_applies_deterministic_rollout_bucket(): void
    {
        ProductFeatureFlag::query()->create([
            'key' => 'project_uploads',
            'enabled' => true,
            'rollout_percentage' => 25,
            'owner' => 'learning',
            'reason' => 'staged release',
        ]);

        $service = app(ProductFeatureFlagService::class);
        self::assertTrue($service->clientSnapshot(24)['flags']['project_uploads']);
        self::assertFalse($service->clientSnapshot(25)['flags']['project_uploads']);
    }

    public function test_disaster_recovery_mode_closes_checkout_in_both_server_and_client_contracts(): void
    {
        $service = app(ProductFeatureFlagService::class);
        config(['operations.disaster_recovery_mode' => false]);
        $normal = $service->clientSnapshot(45);

        self::assertTrue($service->enabled('checkout', 45));
        self::assertTrue($normal['flags']['checkout']);

        config(['operations.disaster_recovery_mode' => true]);
        $recovery = $service->clientSnapshot(45);

        self::assertFalse($service->enabled('checkout', 45));
        self::assertFalse($recovery['flags']['checkout']);
        self::assertFalse($service->operationalSnapshot()['checkout']['enabled']);
        self::assertNotSame($normal['version'], $recovery['version']);
    }

    public function test_expired_playback_decision_uses_the_same_fallback_in_all_consumers(): void
    {
        ProductFeatureFlag::query()->create([
            'key' => 'playback', 'enabled' => false, 'rollout_percentage' => 0,
            'owner' => 'operations', 'reason' => 'Temporary incident decision', 'expires_at' => now()->subMinute(),
        ]);
        $service = app(ProductFeatureFlagService::class);
        self::assertTrue($service->enabled('playback'));
        self::assertTrue($service->clientSnapshot(99)['flags']['playback']);
        $operations = $service->operationalSnapshot()['playback'];
        self::assertTrue($operations['enabled']);
        self::assertSame(100, $operations['rollout_percentage']);
        self::assertSame('Temporary incident decision', $operations['reason']);
    }

    public function test_active_partial_rollout_is_preserved_and_server_matches_the_client_for_real_subjects(): void
    {
        ProductFeatureFlag::query()->create([
            'key' => 'playback', 'enabled' => true, 'rollout_percentage' => 35,
            'owner' => 'operations', 'reason' => 'Staged decision', 'expires_at' => now()->addHour(),
        ]);
        $service = app(ProductFeatureFlagService::class);
        self::assertTrue($service->operationalSnapshot()['playback']['enabled']);
        self::assertSame(35, $service->operationalSnapshot()['playback']['rollout_percentage']);
        self::assertFalse($service->enabled('playback'));
        $outcomes = [];
        foreach (range(1, 100) as $index) {
            $subject = 'user:'.$index;
            $outcomes[] = $service->enabled('playback', $subject);
            self::assertSame($service->enabled('playback', $subject), $service->clientSnapshot($subject)['flags']['playback']);
        }
        self::assertContains(true, $outcomes);
        self::assertContains(false, $outcomes);
    }

    public function test_versioned_public_endpoint_exposes_only_the_closed_client_snapshot(): void
    {
        ProductFeatureFlag::query()->create([
            'key' => 'checkout',
            'enabled' => false,
            'rollout_percentage' => 100,
            'owner' => 'payments',
            'reason' => 'provider incident',
        ]);

        $this->getJson('/api/v1/product-features?bucket=42')
            ->assertOk()
            ->assertHeader('Cache-Control')
            ->assertJsonPath('data.flags.checkout', false)
            ->assertJsonPath('data.flags.playback', true)
            ->assertJsonMissingPath('data.safe_defaults')
            ->assertJsonMissingPath('data.capabilities')
            ->assertJsonMissingPath('data.checkout.owner')
            ->assertJsonMissingPath('data.checkout.reason');
    }

    public function test_administrator_can_change_a_gate_only_with_a_reason(): void
    {
        $admin = User::query()->forceCreate([
            'name' => 'Operations Admin',
            'email' => 'operations@rokn.test',
            'password' => Hash::make('not-used-in-this-test'),
            'role' => 'admin',
            'active' => true,
        ]);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $page = Livewire::test(ProductFeatureSwitches::class);
        $page->callTableAction('decide', 'ai_chat', ['enabled' => false, 'rollout_percentage' => 100, 'reason' => ''])
            ->assertHasTableActionErrors(['reason']);
        $page->unmountAction()->callTableAction('decide', 'ai_chat', [
            'enabled' => false, 'rollout_percentage' => 100, 'reason' => 'OpenRouter provider incident INC-204',
        ])->assertHasNoTableActionErrors();

        $flag = ProductFeatureFlag::query()->where('key', 'ai_chat')->firstOrFail();
        self::assertFalse($flag->enabled);
        self::assertSame('operations@rokn.test', $flag->owner);
        self::assertSame('OpenRouter provider incident INC-204', $flag->reason);
    }

    public function test_stale_feature_gate_form_cannot_reverse_a_newer_operations_decision(): void
    {
        $admin = User::query()->forceCreate([
            'name' => 'Operations Admin',
            'email' => 'operations-stale@rokn.test',
            'password' => Hash::make('not-used-in-this-test'),
            'role' => 'admin',
            'active' => true,
        ]);
        $this->withoutMiddleware(RequireAdminMfa::class);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('operations'));
        $stale = Livewire::test(ProductFeatureSwitches::class)->mountTableAction('decide', 'checkout');
        Livewire::test(ProductFeatureSwitches::class)->callTableAction('decide', 'checkout', [
            'enabled' => false, 'rollout_percentage' => 0, 'reason' => 'Provider incident INC-301',
        ])->assertHasNoTableActionErrors();
        $stale->setTableActionData([
            'enabled' => true, 'rollout_percentage' => 100, 'reason' => 'Stale browser tab reversal',
        ])->callMountedTableAction()->assertNotified('تغيّر قرار التشغيل');

        $flag = ProductFeatureFlag::query()->where('key', 'checkout')->firstOrFail();
        self::assertFalse((bool) $flag->enabled);
        self::assertSame(0, (int) $flag->rollout_percentage);
        self::assertSame('Provider incident INC-301', $flag->reason);
    }

    public function test_database_recovery_blocks_receipt_and_cancel_writes_but_allows_checkout_reads(): void
    {
        $user = User::query()->forceCreate(['name' => 'Buyer', 'role' => 'client', 'active' => true]);
        $this->actingAs($user, 'api');
        config(['operations.disaster_recovery_mode' => true]);
        $checkout = '/api/v1/course-checkouts/12345678-1234-4234-8234-123456789abc';

        $this->postJson('/api/v1/store-purchases/verify')->assertStatus(503)->assertJsonPath('code', 'recovery_in_progress');
        $this->postJson($checkout.'/resume')->assertStatus(503)->assertJsonPath('code', 'recovery_in_progress');
        $this->postJson($checkout.'/cancel')->assertStatus(503)->assertJsonPath('code', 'recovery_in_progress');
        $this->getJson($checkout)->assertNotFound();
        foreach (['whatsapp/webhook', 'rewards/daily', 'claim-coins', 'coin-earning-methods/1/start', 'course-codes/redeem'] as $path) {
            $this->postJson('/api/v1/'.$path)->assertServiceUnavailable()->assertJsonPath('code', 'recovery_in_progress');
        }
        $signed = URL::temporarySignedRoute('course-payment.show', now()->addMinutes(5), [
            'checkoutId' => basename($checkout), 'order' => 1,
        ]);
        $this->get($signed)->assertServiceUnavailable()->assertJsonPath('code', 'recovery_in_progress');
    }

    public function test_checkout_gate_returns_arabic_standard_envelope_and_preserves_recovery_header(): void
    {
        $user = User::query()->forceCreate(['name' => 'Buyer', 'role' => 'client', 'active' => true]);
        $this->actingAs($user, 'api');
        ProductFeatureFlag::query()->create([
            'key' => 'checkout', 'enabled' => false, 'rollout_percentage' => 0,
            'owner' => 'payments', 'reason' => 'Provider maintenance',
        ]);
        $this->postJson('/api/v1/course-checkouts', [])->assertServiceUnavailable()
            ->assertJsonPath('code', 'feature_temporarily_unavailable')
            ->assertJsonPath('feature', 'checkout')->assertJsonPath('retryable', true)
            ->assertJsonPath('data', null)->assertJsonStructure(['server_time'])
            ->assertJsonPath('message', 'الميزة دي مش متاحة دلوقتي');
        config(['operations.disaster_recovery_mode' => true]);
        $this->postJson('/api/v1/course-checkouts', [])->assertServiceUnavailable()
            ->assertHeader('Retry-After', '300')->assertJsonPath('code', 'recovery_in_progress')
            ->assertJsonPath('feature', 'checkout');
    }

    public function test_purchase_and_chat_recovery_routes_remain_available_during_a_pause(): void
    {
        $checkout = '12345678-1234-4234-8234-123456789abc';
        foreach ([
            ['GET', 'course-checkouts'],
            ['GET', "course-checkouts/{$checkout}"],
            ['POST', "course-checkouts/{$checkout}/cancel"],
            ['POST', "course-checkouts/{$checkout}/resume"],
            ['POST', 'store-purchases/verify'],
            ['GET', 'course-chat/messages'],
            ['GET', "course-chat/turns/{$checkout}"],
            ['DELETE', "course-chat/turns/{$checkout}"],
        ] as [$method, $path]) {
            $route = Route::getRoutes()->match(Request::create('/api/v1/'.$path, $method));
            self::assertNotContains('product.feature:checkout', $route->gatherMiddleware(), $path);
            self::assertNotContains('product.feature:ai_chat', $route->gatherMiddleware(), $path);
        }
    }

    public function test_mutating_product_routes_are_bound_to_their_server_kill_switches(): void
    {
        foreach ([
            ['POST', '/api/v1/course-checkouts', 'product.feature:checkout'],
            ['POST', '/api/v1/lessons/7/playback-manifest', 'product.feature:playback'],
            ['POST', '/api/v1/projects/7/submissions', 'product.feature:project_uploads'],
            ['POST', '/api/v1/courses/7/chat', 'product.feature:ai_chat'],
        ] as [$method, $uri, $middleware]) {
            $route = Route::getRoutes()->match(Request::create($uri, $method));
            self::assertContains($middleware, $route->gatherMiddleware(), $uri);
        }
    }
}
