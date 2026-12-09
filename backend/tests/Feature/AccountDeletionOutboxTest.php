<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\SocialProviderUnavailableException;
use App\Jobs\CleanupDeletedAccountPortfolioMedia;
use App\Jobs\DeleteAccountFile;
use App\Models\AccountFileDeletion;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\AccountAiDataErasureService;
use App\Services\AccountDeletionService;
use App\Services\AccountPortfolioErasureService;
use App\Services\BunnyService;
use App\Services\StoredFileReferenceService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

final class AccountDeletionOutboxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('testing', app()->environment());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        // Cleanup dispatch must run after a real outer commit.
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Http::preventStrayRequests();
    }

    public function test_soft_deletion_anonymizes_only_the_deleted_accounts_diagnostics(): void
    {
        Queue::fake();
        $user = User::query()->forceCreate(['role' => 'client', 'active' => true]);
        $other = User::query()->forceCreate(['role' => 'client', 'active' => true]);
        DB::table('client_events')->insert([
            ['user_id' => $user->id, 'error_code' => 'PLAYBACK', 'client_event_id' => (string) Str::uuid(), 'event_name' => 'playback_error', 'platform' => 'android', 'occurred_at' => now()],
            ['user_id' => $other->id, 'error_code' => 'CATALOGUE', 'client_event_id' => (string) Str::uuid(), 'event_name' => 'catalogue_error', 'platform' => 'android', 'occurred_at' => now()],
        ]);

        app(AccountDeletionService::class)->delete($user);

        $this->assertSoftDeleted($user);
        $this->assertDatabaseHas('client_events', ['user_id' => null, 'error_code' => 'PLAYBACK']);
        $this->assertDatabaseHas('client_events', ['user_id' => $other->id, 'error_code' => 'CATALOGUE']);
    }

    public function test_file_reference_is_committed_to_durable_outbox_before_account_path_is_cleared(): void
    {
        Storage::fake('public');
        Queue::fake();
        Storage::disk('public')->put('profiles/private.jpg', 'personal bytes');
        $user = User::query()->forceCreate([
            'name' => 'Delete Me',
            'email' => 'delete@example.test',
            'phone' => '01000000000',
            'password' => bcrypt('password'),
            'profile_image' => 'profiles/private.jpg',
            'role' => 'client', 'active' => true,
            'gender' => 'other',
        ]);
        $user->forceFill(['ai_consent_version' => 'test-v1', 'ai_consent_accepted_at' => now()])->save();

        $result = app(AccountDeletionService::class)->delete($user);

        self::assertTrue($result['local_cleanup_pending']);
        Storage::disk('public')->assertExists('profiles/private.jpg');
        $outbox = AccountFileDeletion::query()->firstOrFail();
        self::assertSame('profiles/private.jpg', $outbox->path);
        self::assertNotSame('profiles/private.jpg', $outbox->getRawOriginal('path'));
        self::assertSame(AccountFileDeletion::STATUS_PENDING, $outbox->status);
        self::assertNotNull(User::withTrashed()->findOrFail($user->id)->deleted_at);
        self::assertNull(User::withTrashed()->findOrFail($user->id)->profile_image);
        self::assertNull(User::withTrashed()->findOrFail($user->id)->ai_consent_version);
        self::assertNull(User::withTrashed()->findOrFail($user->id)->ai_consent_accepted_at);
        Queue::assertPushed(DeleteAccountFile::class, fn ($job) => $job->deletionId === $outbox->id);

        app(DeleteAccountFile::class, ['deletionId' => $outbox->id])
            ->handle(app(StoredFileReferenceService::class));
        Storage::disk('public')->assertMissing('profiles/private.jpg');
        $outbox->refresh();
        self::assertSame(AccountFileDeletion::STATUS_COMPLETED, $outbox->status);
        self::assertNull($outbox->path);

        // The worker is safely idempotent after completion.
        app(DeleteAccountFile::class, ['deletionId' => $outbox->id])
            ->handle(app(StoredFileReferenceService::class));
        self::assertSame(AccountFileDeletion::STATUS_COMPLETED, $outbox->fresh()->status);
    }

    public function test_apple_revocation_failure_preserves_account_and_can_be_retried_before_erasure(): void
    {
        Queue::fake();
        $this->configureAppleTestKey();
        $user = User::query()->forceCreate([
            'name' => 'Apple Learner', 'email' => 'apple@example.test',
            'password' => bcrypt('password'), 'role' => 'client', 'active' => true, 'gender' => 'other',
        ]);
        $account = SocialAccount::query()->create([
            'user_id' => $user->id, 'provider' => 'apple', 'provider_user_id' => 'apple-user',
            'apple_client_id' => 'com.rokn', 'apple_refresh_token' => 'encrypted-delete-token',
        ]);
        $stored = $account->getRawOriginal('apple_refresh_token');
        self::assertNotSame('encrypted-delete-token', $stored);
        Http::fake(['https://appleid.apple.com/auth/revoke' => Http::sequence()->push([], 503)->push([], 200)]);
        try {
            app(AccountDeletionService::class)->delete($user);
            self::fail('An Apple outage must not erase the account or its grant.');
        } catch (SocialProviderUnavailableException $exception) {
            self::assertSame('Apple authorization revocation is unavailable.', $exception->getMessage());
        }
        self::assertNull($user->fresh()->deleted_at);
        self::assertSame('Apple Learner', $user->fresh()->name);
        self::assertSame($stored, $account->fresh()->getRawOriginal('apple_refresh_token'));
        self::assertSame(0, AccountFileDeletion::query()->count());

        app(AccountDeletionService::class)->delete($user);
        self::assertNotNull(User::withTrashed()->findOrFail($user->id)->deleted_at);
        self::assertSame(0, SocialAccount::query()->where('user_id', $user->id)->count());
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://appleid.apple.com/auth/revoke'
            && $request['token_type_hint'] === 'refresh_token'
            && $request['token'] === 'encrypted-delete-token'
            && $request['client_id'] === 'com.rokn');
    }

    public function test_legacy_apple_account_without_retained_tokens_is_still_deletable(): void
    {
        Queue::fake();
        Http::fake();
        $user = User::query()->forceCreate([
            'name' => 'Legacy Apple', 'email' => 'legacy-apple@example.test',
            'password' => bcrypt('password'), 'role' => 'client', 'active' => true, 'gender' => 'other',
        ]);
        SocialAccount::query()->create([
            'user_id' => $user->id, 'provider' => 'apple', 'provider_user_id' => 'legacy-user',
        ]);
        app(AccountDeletionService::class)->delete($user);
        self::assertNotNull(User::withTrashed()->findOrFail($user->id)->deleted_at);
        Http::assertNothingSent();
    }

    public function test_local_rollback_after_apple_revocation_can_repeat_the_idempotent_revoke(): void
    {
        Queue::fake();
        Storage::fake('public');
        Storage::disk('public')->put('profiles/rollback.jpg', 'private bytes');
        $this->configureAppleTestKey();
        $user = User::query()->forceCreate([
            'name' => 'Rollback Learner', 'email' => 'rollback@example.test',
            'password' => bcrypt('password'), 'role' => 'client', 'active' => true, 'gender' => 'other',
            'profile_image' => 'profiles/rollback.jpg',
        ]);
        $account = SocialAccount::query()->create([
            'user_id' => $user->id, 'provider' => 'apple', 'provider_user_id' => 'rollback-user',
            'apple_client_id' => 'com.rokn', 'apple_refresh_token' => 'rollback-refresh-token',
        ]);
        Http::fake(['https://appleid.apple.com/auth/revoke' => Http::response('', 200)]);
        $failOnce = true;
        User::saving(function (User $saving) use (&$failOnce): void {
            if ($failOnce && $saving->name === 'حساب محذوف') {
                $failOnce = false;
                throw new \RuntimeException('Simulated local transaction failure.');
            }
        });
        try {
            app(AccountDeletionService::class)->delete($user);
            self::fail('The simulated transaction must fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated local transaction failure.', $exception->getMessage());
        }
        self::assertNotNull($account->fresh());
        self::assertNull($user->fresh()->deleted_at);
        self::assertSame('profiles/rollback.jpg', $user->fresh()->profile_image);
        self::assertSame(0, AccountFileDeletion::query()->count());
        Storage::disk('public')->assertExists('profiles/rollback.jpg');
        Queue::assertNothingPushed();
        app(AccountDeletionService::class)->delete($user);
        self::assertNotNull(User::withTrashed()->findOrFail($user->id)->deleted_at);
        self::assertSame('profiles/rollback.jpg', AccountFileDeletion::query()->sole()->path);
        Queue::assertPushed(DeleteAccountFile::class, 1);
        Http::assertSentCount(2);
    }

    public function test_data_erasure_owners_reject_calls_outside_the_account_transaction(): void
    {
        foreach ([AccountAiDataErasureService::class, AccountPortfolioErasureService::class] as $service) {
            try {
                app($service)->eraseWithinDeletion(7);
                self::fail('Account data erasure must be transactional.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('account-deletion transaction', $error->getMessage());
            }
        }
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_account_erases_portfolio_content_but_keeps_private_remote_references_until_cleanup(): void
    {
        Queue::fake();
        [$user, $itemId, $mediaId, $emptyItemId, $otherItemId] = $this->portfolioFixture();
        $result = app(AccountDeletionService::class)->delete($user);
        self::assertTrue($result['remote_portfolio_cleanup_pending']);
        self::assertFalse($result['local_cleanup_pending']);
        self::assertFalse(DB::table('portfolio_items')->where('id', $emptyItemId)->exists());
        $item = DB::table('portfolio_items')->find($itemId);
        foreach (['title', 'description', 'slug', 'role', 'tools', 'external_url'] as $field) {
            self::assertNull($item->$field);
        }
        self::assertFalse((bool) $item->is_public);
        self::assertFalse((bool) $item->is_featured);
        $media = DB::table('portfolio_media')->find($mediaId);
        self::assertNull($media->caption);
        self::assertSame('portfolio/private.jpg', $media->file_path);
        self::assertSame('Other learner', DB::table('portfolio_items')->where('id', $otherItemId)->value('title'));
        $this->assertDatabaseMissing('portfolio_publications', ['user_id' => $user->id]);
        self::assertSame(1, DB::table('portfolio_publications')->count());
        Queue::assertPushed(CleanupDeletedAccountPortfolioMedia::class, 1);
    }

    public function test_portfolio_erasure_and_its_callback_roll_back_with_account_identity(): void
    {
        Queue::fake();
        [$user, $itemId, $mediaId, $emptyItemId] = $this->portfolioFixture();
        $failOnce = true;
        User::saving(static function (User $saving) use (&$failOnce): void {
            if ($failOnce && $saving->name === 'حساب محذوف') {
                $failOnce = false;
                throw new \RuntimeException('identity write failed');
            }
        });
        try {
            app(AccountDeletionService::class)->delete($user);
            self::fail('The simulated identity failure must roll back portfolio erasure.');
        } catch (\RuntimeException $error) {
            self::assertSame('identity write failed', $error->getMessage());
        }
        self::assertSame('Private work', DB::table('portfolio_items')->where('id', $itemId)->value('title'));
        self::assertSame('Private caption', DB::table('portfolio_media')->where('id', $mediaId)->value('caption'));
        self::assertTrue(DB::table('portfolio_items')->where('id', $emptyItemId)->exists());
        self::assertNull($user->fresh()->deleted_at);
        $this->assertDatabaseHas('portfolio_publications', ['user_id' => $user->id]);
        Queue::assertNothingPushed();
        app(AccountDeletionService::class)->delete($user);
        Queue::assertPushed(CleanupDeletedAccountPortfolioMedia::class, 1);
    }

    public function test_portfolio_queue_failure_preserves_private_recovery_rows_for_the_scheduler(): void
    {
        Queue::fake();
        [$user, $itemId, $mediaId] = $this->portfolioFixture();
        $original = app(Dispatcher::class);
        $failed = Mockery::mock(Dispatcher::class);
        $failed->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('broker unavailable'));
        $this->app->instance(Dispatcher::class, $failed);
        $result = app(AccountDeletionService::class)->delete($user);
        self::assertTrue($result['remote_portfolio_cleanup_pending']);
        self::assertNotNull(User::withTrashed()->findOrFail($user->id)->deleted_at);
        self::assertFalse((bool) DB::table('portfolio_items')->where('id', $itemId)->value('is_public'));
        self::assertSame('portfolio/private.jpg', DB::table('portfolio_media')->where('id', $mediaId)->value('file_path'));
        $this->app->instance(Dispatcher::class, $original);
        $this->artisan('privacy:cleanup-portfolio-media')->assertExitCode(0);
        Queue::assertPushed(CleanupDeletedAccountPortfolioMedia::class,
            fn ($job) => $job->uniqueId() === 'deleted-account-portfolio:'.$user->id);
    }

    public function test_failed_remote_cleanup_can_retry_without_losing_the_original_file_reference(): void
    {
        Queue::fake();
        [$user, $itemId, $mediaId] = $this->portfolioFixture();
        app(AccountDeletionService::class)->delete($user);
        $bunny = Mockery::mock(BunnyService::class);
        $bunny->shouldReceive('deleteFileFromStorage')->twice()->with('portfolio/private.jpg')->andReturn(false, true);
        $coordinator = new CleanupDeletedAccountPortfolioMedia($user->id);
        $coordinator->handle($bunny, app(StoredFileReferenceService::class));
        $jobs = Queue::pushed(CleanupDeletedAccountPortfolioMedia::class);
        $job = $jobs->first(fn ($queued) => $queued->uniqueId() === $coordinator->uniqueId().':'.$mediaId);
        self::assertInstanceOf(CleanupDeletedAccountPortfolioMedia::class, $job);
        try {
            $job->handle($bunny, app(StoredFileReferenceService::class));
            self::fail('Remote failure must preserve retryable references.');
        } catch (\RuntimeException $error) {
            self::assertSame('Bunny portfolio media cleanup is temporarily unavailable.', $error->getMessage());
        }
        self::assertTrue(DB::table('portfolio_items')->where('id', $itemId)->exists());
        self::assertSame('portfolio/private.jpg', DB::table('portfolio_media')->where('id', $mediaId)->value('file_path'));
        $job->handle($bunny, app(StoredFileReferenceService::class));
        self::assertFalse(DB::table('portfolio_media')->where('id', $mediaId)->exists());
        self::assertFalse(DB::table('portfolio_items')->where('id', $itemId)->exists());
        // Replayed delivery is harmless after the last reference was removed.
        $job->handle($bunny, app(StoredFileReferenceService::class));
    }

    public function test_empty_portfolio_is_removed_without_scheduling_remote_work(): void
    {
        Queue::fake();
        [$user, $itemId, $mediaId, $emptyItemId] = $this->portfolioFixture();
        DB::table('portfolio_media')->where('id', $mediaId)->delete();
        $result = app(AccountDeletionService::class)->delete($user);
        self::assertFalse($result['remote_portfolio_cleanup_pending']);
        self::assertSame(0, DB::table('portfolio_items')->whereIn('id', [$itemId, $emptyItemId])->count());
        Queue::assertNothingPushed();
    }

    /** @return array{User, int, int, int, int} */
    private function portfolioFixture(): array
    {
        $user = User::query()->forceCreate(['name' => 'Portfolio learner', 'email' => 'portfolio@example.test',
            'password' => bcrypt('password'), 'role' => 'client', 'active' => true, 'gender' => 'other']);
        $itemId = DB::table('portfolio_items')->insertGetId([
            'user_id' => $user->id, 'title' => 'Private work', 'description' => 'Private description',
            'slug' => 'private-work', 'role' => 'Designer', 'tools' => '["design"]',
            'external_url' => 'https://example.test/private', 'is_public' => true, 'is_featured' => true,
        ]);
        $mediaId = DB::table('portfolio_media')->insertGetId([
            'portfolio_item_id' => $itemId, 'file_path' => 'portfolio/private.jpg',
            'file_type' => 'image', 'caption' => 'Private caption',
        ]);
        $emptyItemId = DB::table('portfolio_items')->insertGetId(['user_id' => $user->id, 'title' => 'Empty work']);
        $other = User::query()->forceCreate(['name' => 'Other learner', 'role' => 'client', 'active' => true]);
        $otherItemId = DB::table('portfolio_items')->insertGetId(['user_id' => $other->id, 'title' => 'Other learner']);
        foreach ([$user, $other] as $owner) {
            $content = json_encode(['headline' => $owner->name], JSON_THROW_ON_ERROR);
            DB::table('portfolio_publications')->insert([
                'user_id' => $owner->id,
                'revision' => 1,
                'content_hash' => hash('sha256', $content),
                'content' => $content,
                'published_at' => now(),
            ]);
        }

        return [$user, $itemId, $mediaId, $emptyItemId, $otherItemId];
    }

    private function configureAppleTestKey(): void
    {
        $configurationPath = storage_path('openssl-test.cnf');
        file_put_contents($configurationPath, "[ req ]\ndistinguished_name = req_distinguished_name\n[ req_distinguished_name ]\n");
        $key = openssl_pkey_new([
            'config' => $configurationPath,
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        self::assertTrue(openssl_pkey_export($key, $pem, null, ['config' => $configurationPath]));
        $keyPath = storage_path('apple-test.p8');
        file_put_contents($keyPath, $pem);
        config([
            'services.apple.client_id' => 'com.rokn', 'services.apple.team_id' => 'TESTTEAM01',
            'services.apple.key_id' => 'TESTKEY001', 'services.apple.key_file' => $keyPath,
            'services.apple.private_key_base64' => null,
        ]);
    }
}
