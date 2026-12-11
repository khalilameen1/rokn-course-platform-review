<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Jobs\ProcessInternalSignal;
use App\Jobs\SendAdminPasswordResetLink;
use App\Models\User;
use App\Notifications\AdminPasswordChanged;
use App\Services\AdminHeaderNotificationService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class AdminLoginSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('role')->default('admin');
            $table->boolean('active')->default(true);
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('password_resets', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('api_tokens', function (Blueprint $table): void {
            $table->string('name')->default('app');
            $table->text('abilities')->nullable();
            $table->string('token')->primary();
            $table->foreignId('user_id');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('api_tokens');
        Schema::dropIfExists('password_resets');
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    public function test_login_validates_email_and_password_before_authentication(): void
    {
        $this->post('/login', [
            'email' => 'not-an-email',
            'password' => '',
        ])->assertRedirect()->assertSessionHasErrors(['email', 'password']);

        $this->assertGuest('web');
    }

    public function test_failed_login_is_generic_and_limited_by_normalized_email_and_ip(): void
    {
        $this->createAdmin('admin@rokn.test', 'correct-password');

        $knownFailure = $this->post('/login', [
            'email' => ' ADMIN@ROKN.TEST ',
            'password' => 'wrong-password',
        ])->assertRedirect()->assertSessionHasErrors('email');
        $knownMessage = $knownFailure->getSession()->get('errors')->first('email');

        $unknownFailure = $this->post('/login', [
            'email' => 'missing@rokn.test',
            'password' => 'wrong-password',
        ])->assertRedirect()->assertSessionHasErrors('email');
        self::assertSame($knownMessage, $unknownFailure->getSession()->get('errors')->first('email'));
        self::assertSame('بيانات الدخول غير صحيحة.', $knownMessage);

        // The first known-account failure already consumed one attempt.
        for ($attempt = 2; $attempt <= 5; $attempt++) {
            $this->post('/login', [
                'email' => 'admin@rokn.test',
                'password' => 'wrong-password',
            ])->assertRedirect()->assertSessionHasErrors('email');
        }

        $key = $this->limiterKey('admin@rokn.test', '127.0.0.1');
        self::assertTrue(RateLimiter::tooManyAttempts($key, 5));
        $blocked = $this->post('/login', [
            'email' => 'admin@rokn.test',
            'password' => 'correct-password',
        ])->assertRedirect()->assertSessionHasErrors('email');
        self::assertSame(
            'محاولات كثيرة. حاول مرة أخرى بعد قليل.',
            $blocked->getSession()->get('errors')->first('email')
        );
        $this->assertGuest('web');
    }

    public function test_success_rotates_session_and_clears_credential_limiter(): void
    {
        $admin = $this->createAdmin('owner@rokn.test', 'correct-password');
        $key = $this->limiterKey('owner@rokn.test', '127.0.0.1');
        RateLimiter::hit($key, 60);

        $session = $this->app['session.store'];
        $session->setId(str_repeat('a', 40));
        $oldSessionId = $session->getId();

        $this->post('/login', [
            'email' => 'OWNER@ROKN.TEST',
            'password' => 'correct-password',
            'remember' => 'on',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin, 'web');
        self::assertSame(0, RateLimiter::attempts($key));
        self::assertNotSame($oldSessionId, $this->app['session.store']->getId());
    }

    public function test_dashboard_login_accepts_only_administrator_and_moderator_roles(): void
    {
        foreach (['client', 'teacher'] as $role) {
            $user = $this->createUser("{$role}@rokn.test", 'correct-password', $role);

            $response = $this->post('/login', [
                'email' => $user->email,
                'password' => 'correct-password',
            ])->assertRedirect()->assertSessionHasErrors('email');

            self::assertSame(
                'بيانات الدخول غير صحيحة.',
                $response->getSession()->get('errors')->first('email')
            );
            $this->assertGuest('web');
        }

        $moderator = $this->createUser('moderator@rokn.test', 'correct-password', 'Moderator');
        $this->post('/login', [
            'email' => $moderator->email,
            'password' => 'correct-password',
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($moderator, 'web');
    }

    public function test_public_web_registration_is_not_routable(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Unexpected Account',
            'email' => 'unexpected@rokn.test',
            'password' => 'correct-password',
            'password_confirmation' => 'correct-password',
        ])->assertNotFound();

        self::assertFalse(User::query()->where('email', 'unexpected@rokn.test')->exists());
    }

    public function test_a_learner_web_session_cannot_read_or_write_the_dashboard(): void
    {
        $learner = $this->createUser('learner@rokn.test', 'learner-password', 'client');
        $this->actingAs($learner, 'web');

        $this->get('/dashboard/product-operations')->assertForbidden();
        $this->post(route('admin.mfa.challenge.verify'))->assertForbidden();
        $this->post('/dashboard/product-operations/features/checkout', ['enabled' => false])->assertNotFound();
        $this->get('/operations')->assertForbidden();
    }

    public function test_legacy_home_target_never_renders_a_second_dashboard_surface(): void
    {
        $this->get('/home')->assertRedirect(route('landing'));

        $admin = $this->createAdmin('home-admin@rokn.test', 'correct-password');
        $this->actingAs($admin, 'web')
            ->get('/home')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_password_reset_mail_is_limited_to_dashboard_roles_without_enumeration(): void
    {
        Notification::fake();
        Queue::fake();
        $admin = $this->createAdmin('reset-admin@rokn.test', 'correct-password');
        $client = $this->createUser('reset-client@rokn.test', 'correct-password', 'client');

        foreach ([$client->email, 'missing-reset@rokn.test', strtoupper($admin->email)] as $email) {
            $this->post('/password/email', ['email' => $email])
                ->assertRedirect()->assertSessionHas('status', trans(Password::RESET_LINK_SENT));
        }
        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_resets', 0);
        Queue::assertPushed(SendAdminPasswordResetLink::class, 3);
        foreach (Queue::pushed(SendAdminPasswordResetLink::class) as $job) {
            app()->call([$job, 'handle']);
        }
        Notification::assertNotSentTo($client, ResetPassword::class);
        Notification::assertSentTo($admin, ResetPassword::class);
    }

    public function test_password_reset_queue_outage_never_becomes_a_public_server_error(): void
    {
        $admin = $this->createAdmin('mail-outage-admin@rokn.test', 'correct-password');
        Bus::shouldReceive('dispatch')
            ->once()
            ->andThrow(new \RuntimeException('queue unavailable'));
        Log::spy();

        $this->post('/password/email', ['email' => $admin->email])
            ->assertRedirect()
            ->assertSessionHas('status');

        Log::shouldHaveReceived('warning')
            ->once()
            ->with(
                'Dashboard password reset request could not be dispatched.',
                \Mockery::on(fn (array $context): bool => $context['email_hash'] === hash('sha256', $admin->email)
                    && $context['exception'] === \RuntimeException::class
                )
            );
    }

    public function test_legacy_learner_reset_token_cannot_create_a_web_password_session(): void
    {
        $client = $this->createUser('legacy-client@rokn.test', 'correct-password', 'client');
        $oldHash = $client->password;
        $token = Password::broker()->createToken($client);

        $this->post('/password/reset', [
            'token' => $token,
            'email' => $client->email,
            'password' => 'new-correct-password',
            'password_confirmation' => 'new-correct-password',
        ])->assertRedirect()->assertSessionHasErrors('email');

        self::assertSame($oldHash, $client->fresh()->password);
        $this->assertGuest('web');
    }

    public function test_dashboard_role_can_complete_password_reset_and_returns_to_mfa_gate(): void
    {
        (require database_path('migrations/2026_09_01_000078_create_internal_signals_table.php'))->up();
        Queue::fake([ProcessInternalSignal::class]);
        Notification::fake();
        $moderator = $this->createUser('recover-moderator@rokn.test', 'correct-password', 'moderator');
        $token = Password::broker()->createToken($moderator);
        DB::table('api_tokens')->insert(['user_id' => $moderator->id, 'token' => hash('sha256', 'previous-session')]);

        $this->withSession(['admin_mfa_verified_user_id' => $moderator->id])->post('/password/reset', [
            'token' => $token,
            'email' => strtoupper($moderator->email),
            'password' => 'new-correct-password',
            'password_confirmation' => 'new-correct-password',
        ])->assertRedirect('/dashboard')->assertSessionMissing('admin_mfa_verified_user_id');

        self::assertTrue(Hash::check('new-correct-password', $moderator->fresh()->password));
        $this->assertAuthenticatedAs($moderator, 'web');
        $this->assertDatabaseMissing('api_tokens', ['user_id' => $moderator->id]);
        $this->assertDatabaseMissing('password_resets', ['email' => $moderator->email]);
        Notification::assertNothingSent();
        Queue::assertPushed(ProcessInternalSignal::class, 1);
        app()->call([Queue::pushed(ProcessInternalSignal::class)->sole(), 'handle']);
        Notification::assertSentOnDemand(AdminPasswordChanged::class, fn ($notice, $channels, $recipient) => $channels === ['mail']
            && $recipient->routeNotificationFor('mail') === $moderator->email);

        auth('web')->logout();
        $this->post('/password/reset', [
            'token' => $token,
            'email' => $moderator->email,
            'password' => 'second-correct-password',
            'password_confirmation' => 'second-correct-password',
        ])->assertRedirect()->assertSessionHasErrors('email');

        self::assertTrue(Hash::check('new-correct-password', $moderator->fresh()->password));
        Notification::assertSentOnDemandTimes(AdminPasswordChanged::class, 1);
        Queue::assertPushed(ProcessInternalSignal::class, 1);
        $this->assertGuest('web');
    }

    public function test_inactive_administrator_cannot_login_or_keep_an_existing_session(): void
    {
        $admin = $this->createAdmin('inactive@rokn.test', 'correct-password');
        $admin->forceFill(['active' => false])->save();

        $this->post('/login', [
            'email' => 'inactive@rokn.test',
            'password' => 'correct-password',
        ])->assertRedirect()->assertSessionHasErrors('email');
        $this->assertGuest('web');

        $this->actingAs($admin, 'web')
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_both_dashboard_roles_have_one_visible_native_logout_form_outside_account_menu(): void
    {
        $this->app->instance(AdminHeaderNotificationService::class, new class
        {
            public function for($user): array
            {
                return ['items' => collect(), 'unread_count' => 0];
            }
        });
        foreach (['admin', 'moderator'] as $role) {
            $this->actingAs($this->createUser($role.'-header@rokn.test', 'password', $role));
            $this->withSession(['_token' => 'logout-csrf-fixture']);
            $html = view('filament.staff-notifications')->render();
            $document = new \DOMDocument;
            @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new \DOMXPath($document);
            self::assertSame(1, $xpath->query('//form[@id="logoutForm"]')->length);
            $form = $xpath->query('//form[@id="logoutForm" and not(ancestor::*[@id="userMenu"])]')->item(0);
            self::assertNotNull($form, 'Logout must be visible without opening the account dropdown.');
            self::assertSame('post', $form->getAttribute('method'));
            self::assertSame(route('logout'), $form->getAttribute('action'));
            self::assertStringNotContainsString('d-none', $form->getAttribute('class'));
            self::assertSame(1, $xpath->query('.//button[@type="submit"]', $form)->length);
            self::assertSame('تسجيل الخروج', trim($form->textContent));
            self::assertSame('logout-csrf-fixture', $xpath->query('.//input[@name="_token"]', $form)->item(0)->getAttribute('value'));
            self::assertFalse($xpath->query('.//button', $form)->item(0)->hasAttribute('onclick'));
        }
    }

    public function test_logout_invalidates_old_identity_and_allows_switching_dashboard_roles_without_deleting_users(): void
    {
        $admin = $this->createAdmin('switch-admin@rokn.test', 'correct-password');
        $moderator = $this->createUser('switch-moderator@rokn.test', 'correct-password', 'moderator');
        foreach ([$admin, $moderator] as $user) {
            $this->post('/login', ['email' => $user->email, 'password' => 'correct-password'])
                ->assertRedirect(route('admin.dashboard'));
            $this->assertAuthenticatedAs($user, 'web');
            $this->withSession(['admin_mfa_verified_user_id' => $user->id, 'private-marker' => 'old-owner']);
            $oldId = $this->app['session.store']->getId();
            $oldToken = $this->app['session.store']->token();
            $this->post(route('logout'))->assertRedirect(route('login'));
            $this->assertGuest('web');
            self::assertNotSame($oldId, $this->app['session.store']->getId());
            self::assertNotSame($oldToken, $this->app['session.store']->token());
            self::assertFalse($this->app['session.store']->has('private-marker'));
            self::assertFalse($this->app['session.store']->has('admin_mfa_verified_user_id'));
            $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
        }
        self::assertSame(2, User::query()->count());
        $this->get(route('logout'))->assertStatus(405);
    }

    public function test_dashboard_logout_requires_the_current_csrf_token(): void
    {
        // Laravel normally bypasses CSRF in tests; exercise the real middleware
        // check for this account-changing form instead of relying on that bypass.
        $this->app->instance(VerifyCsrfToken::class,
            new class($this->app, $this->app['encrypter']) extends VerifyCsrfToken
            {
                protected function runningUnitTests()
                {
                    return false;
                }
            });
        $admin = $this->createAdmin('csrf-admin@rokn.test', 'correct-password');
        $this->actingAs($admin)->withSession(['_token' => 'current-csrf-token']);
        $this->postJson(route('logout'))->assertStatus(419);
        $this->assertAuthenticatedAs($admin, 'web');
        $this->postJson(route('logout'), ['_token' => 'current-csrf-token'])
            ->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    private function createAdmin(string $email, string $password): User
    {
        return $this->createUser($email, $password, 'admin');
    }

    private function createUser(string $email, string $password, string $role): User
    {
        return User::query()->forceCreate([
            'name' => 'Rokn Admin',
            'email' => $email,
            'password' => Hash::make($password),
            'role' => $role,
            'active' => true,
        ]);
    }

    private function limiterKey(string $email, string $ip): string
    {
        return 'admin-login:'.hash('sha256', strtolower(trim($email)).'|'.$ip);
    }
}
