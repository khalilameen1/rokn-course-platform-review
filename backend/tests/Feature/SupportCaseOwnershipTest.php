<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeleteAccountFile;
use App\Models\AccountFileDeletion;
use App\Models\FeedbackReport;
use App\Models\SupportCaseMessage;
use App\Models\User;
use App\Services\StoredFileReferenceService;
use App\Services\SupportCaseReadService;
use App\Services\SupportCaseScreenshotService;
use App\Services\SupportCaseService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class SupportCaseOwnershipTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Screenshot staging commits the orphan ledger before writing bytes.
        // An outer test transaction would hide that real admission boundary.
        $this->artisan('migrate:fresh')->assertExitCode(0);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('feedback');
        $this->freezeTime();
    }

    public function test_customer_reads_hide_internal_content_without_resolving_a_writer_or_image_processor(): void
    {
        $owner = $this->owner();
        $token = $owner->generateApiToken();
        $report = $this->report(['user_id' => $owner->id]);
        $visible = $this->message($report, 'customer', 'Visible answer');
        $hidden = $this->message($report, 'internal', 'Private staff note');
        $report->attachments()->create([
            'support_case_message_id' => $hidden->id, 'disk' => 'feedback', 'path' => 'private.jpg',
            'mime_type' => 'image/jpeg', 'size_bytes' => 100, 'scan_status' => 'sanitized',
        ]);
        $report->attachments()->create([
            'support_case_message_id' => $visible->id, 'disk' => 'feedback', 'path' => 'corrupt.jpg',
            'mime_type' => 'image/jpeg', 'size_bytes' => 100, 'scan_status' => 'corrupt',
        ]);
        $before = $report->refresh()->getAttributes();
        foreach ([SupportCaseService::class, SupportCaseScreenshotService::class] as $class) {
            $this->app->bind($class, static function (): never {
                throw new \LogicException('Customer reads must not resolve writers or image processing');
            });
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        $payload = app(SupportCaseReadService::class)->customerPayload($report);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        self::assertNotEmpty($queries);
        foreach ($queries as $query) {
            self::assertMatchesRegularExpression('/^\s*select\b/i', $query['query']);
        }
        self::assertCount(1, $payload['messages']);
        self::assertSame('Visible answer', $payload['messages'][0]['text']);
        self::assertSame([], $payload['messages'][0]['attachments']);
        self::assertSame([], $payload['attachments']);
        self::assertSame($before, $report->fresh()->getAttributes());
        $this->withToken($token)->getJson('/api/v1/feedback/'.$report->public_id)
            ->assertOk()->assertJsonCount(1, 'data.messages')->assertDontSee('Private staff note');
        $this->withToken($token)->getJson('/api/v1/feedback')->assertOk()->assertJsonCount(1, 'data.items');
    }

    public function test_delivery_follows_the_current_attachment_audience(): void
    {
        $owner = $this->owner();
        $report = $this->report(['user_id' => $owner->id]);
        $message = $this->message($report, SupportCaseMessage::VISIBILITY_CUSTOMER, 'Visible answer');
        $bytes = 'sanitized image body';
        $attachment = $report->attachments()->create([
            'support_case_message_id' => $message->id,
            'disk' => 'feedback',
            'path' => 'visible.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'scan_status' => 'sanitized',
        ]);
        Storage::disk('feedback')->put($attachment->path, $bytes);

        $detail = '/api/v1/feedback/'.$report->public_id;
        $this->withToken($owner->generateApiToken());
        $link = $this->getJson($detail)->assertOk()
            ->json('data.messages.0.attachments.0.url');
        $this->get($link)->assertOk()->assertContent($bytes);

        $message->update(['visibility' => SupportCaseMessage::VISIBILITY_INTERNAL]);

        $this->getJson($detail)->assertOk()->assertJsonCount(0, 'data.messages');
        $this->getJson('/api/v1/feedback')->assertOk()
            ->assertJsonCount(0, 'data.items.0.messages');
        $this->get($link)->assertNotFound();
        Storage::disk('feedback')->assertExists($attachment->path);
    }

    public function test_case_reads_and_reply_receipts_carry_the_committed_version(): void
    {
        $owner = $this->owner();
        $staff = $this->owner('admin');
        $report = $this->report(['user_id' => $owner->id, 'status' => 'waiting_for_user']);
        $this->withToken($owner->generateApiToken());
        $url = '/api/v1/feedback/'.$report->public_id;

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.status', 'waiting_for_you');
        $acknowledgement = $this->postJson($url.'/messages', [
            'client_request_id' => (string) Str::uuid(),
            'message' => 'هذه تفاصيل الخطوات التي جرّبتها',
        ])->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.status', 'in_progress');

        app(SupportCaseService::class)->updateState($report->fresh(), [
            'version' => 2,
            'status' => 'resolved',
            'priority' => 'normal',
        ], $staff->id);

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.version', 3)
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.updated_at', $acknowledgement->json('data.updated_at'))
            ->assertJsonPath('data.messages.0.public_id', $acknowledgement->json('data.messages.0.public_id'));
    }

    public function test_support_reads_and_replies_have_separate_account_quotas(): void
    {
        $owner = $this->owner();
        $this->withToken($owner->generateApiToken());
        $report = $this->report(['user_id' => $owner->id]);
        $url = '/api/v1/feedback/'.$report->public_id;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->getJson($attempt % 2 === 0 ? '/api/v1/feedback' : $url)->assertOk();
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($url.'/messages', [
                'client_request_id' => (string) Str::uuid(),
                'message' => 'تفاصيل البلاغ رقم '.$attempt,
            ])->assertOk();
        }

        $this->app['auth']->forgetGuards();
        $this->withToken($owner->generateApiToken());
        $this->postJson($url.'/messages', [
            'client_request_id' => (string) Str::uuid(),
            'message' => 'تحديث من جهاز آخر لنفس الحساب',
        ])->assertStatus(429)->assertHeader('Retry-After');
        $this->getJson($url)->assertOk()->assertJsonCount(5, 'data.messages');
        $this->getJson('/api/v1/feedback')->assertOk();
        self::assertSame(5, $report->messages()->count());
    }

    public function test_support_requires_login_and_cases_can_only_be_opened_and_updated_by_the_owner(): void
    {
        $owner = $this->owner();
        $report = $this->report(['user_id' => $owner->id]);
        $url = '/api/v1/feedback/'.$report->public_id;
        $input = ['client_request_id' => (string) Str::uuid(), 'message' => 'متابعة الطلب'];

        $this->getJson($url)->assertUnauthorized();
        $this->postJson('/api/v1/support/widget-session', $input)->assertUnauthorized();
        $this->postJson($url.'/messages', $input)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->owner()->generateApiToken());
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/messages', $input)->assertNotFound();

        self::assertSame(1, FeedbackReport::query()->count());
        self::assertSame(0, $report->messages()->count());
    }

    public function test_http_screenshot_receipt_replays_without_duplicate_bytes_and_signed_links_expire(): void
    {
        $image = UploadedFile::fake()->image('screen.png', 2100, 100)->size(2);
        $data = [
            'client_request_id' => (string) Str::uuid(), 'category' => 'bug',
            'message' => 'الصورة توضح المشكلة عند فتح الكورس',
        ];
        $owner = $this->owner();
        $report = $this->report(['user_id' => $owner->id]);
        $token = $owner->generateApiToken();
        $send = fn (array $input) => $this->call(
            'POST', '/api/v1/feedback/'.$report->public_id.'/messages', $input, [], ['screenshot' => $image],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token]
        );
        $first = $send($data)->assertOk();
        $url = $first->json('data.messages.0.attachments.0.url');
        $attachment = $report->attachments()->sole();
        $bytes = Storage::disk('feedback')->get($attachment->path);
        self::assertSame('image/jpeg', $attachment->mime_type);
        self::assertSame(2048, (int) $attachment->width);
        self::assertSame(hash('sha256', $bytes), $attachment->sha256);
        self::assertSame(strlen($bytes), (int) $attachment->size_bytes);
        $send($data)->assertOk()
            ->assertJsonPath('data.public_id', $report->public_id);
        $send([...$data, 'message' => 'رسالة مختلفة تستخدم نفس رقم الطلب'])->assertStatus(409);
        self::assertSame(1, $report->messages()->count());
        self::assertSame(1, $report->attachments()->count());
        self::assertCount(1, Storage::disk('feedback')->allFiles());
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Disposition', 'inline; filename=rokn-support-'.FeedbackReport::caseNumber($report->public_id).'-'.$attachment->id.'.jpg');
        $this->get($url.'&tampered=1')->assertForbidden();
        Storage::disk('feedback')->put($attachment->path, 'bytes different from the checksum');
        $this->get($url)->assertGone();
        $this->get($url)->assertGone();
        self::assertSame('sanitized', $attachment->fresh()->scan_status);
        Storage::disk('feedback')->put($attachment->path, $bytes);
        $this->get($url)->assertOk();
        $this->travel(16)->minutes();
        $this->get($url)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_screenshot_write_failure_can_retry_the_same_message_without_reusing_failed_bytes(): void
    {
        $owner = $this->owner();
        $report = $this->report(['user_id' => $owner->id]);
        $image = UploadedFile::fake()->image('screen.png', 20, 20)->size(2);
        $token = $owner->generateApiToken();
        $data = ['client_request_id' => (string) Str::uuid(), 'message' => 'الصورة توضح المشكلة عند فتح الكورس'];
        $send = fn () => $this->call(
            'POST', '/api/v1/feedback/'.$report->public_id.'/messages', $data, [], ['screenshot' => $image],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token]
        );
        $storage = Storage::disk('feedback');
        $failedPath = null;
        $failing = \Mockery::mock(FilesystemAdapter::class);
        $failing->shouldReceive('put')->once()->andReturnUsing(
            function (string $path, string $bytes, array $options) use ($storage, &$failedPath): bool {
                self::assertSame([], $options);
                self::assertSame($path, AccountFileDeletion::query()->sole()->path);
                $failedPath = $path;
                $storage->put($path, substr($bytes, 0, 5));

                return false;
            }
        );
        Storage::set('feedback', $failing);
        $send()->assertStatus(503)->assertJsonPath('code', 'service_unavailable');
        self::assertSame(0, $report->messages()->count());
        self::assertSame(0, $report->attachments()->count());
        $failedCleanup = AccountFileDeletion::query()->sole();
        Storage::set('feedback', $storage);
        $send()->assertOk();
        $attachment = $report->attachments()->sole();
        self::assertNotSame($failedPath, $attachment->path);
        $this->travel(61)->minutes();
        (new DeleteAccountFile($failedCleanup->id))->handle(app(StoredFileReferenceService::class));
        $storage->assertMissing($failedPath);
        $storage->assertExists($attachment->path);
        $send()->assertOk();
        self::assertSame(1, $report->messages()->count());
        self::assertSame(1, $report->attachments()->count());
        self::assertCount(1, $storage->allFiles());
    }

    public function test_staff_reply_replay_does_not_repeat_events_and_internal_notes_stay_private(): void
    {
        $report = $this->report();
        $staff = $this->owner('admin');
        $writer = app(SupportCaseService::class);
        $id = (string) Str::uuid();
        $first = $writer->appendStaffMessage($report, $staff, 'Public answer', 'customer', $id, 1);
        $replay = $writer->appendStaffMessage($report, $staff, 'Public answer', 'customer', $id, 1);
        self::assertSame($first->id, $replay->id);
        self::assertSame(1, $report->events()->count());
        self::assertSame(2, (int) $report->fresh()->version);
        $writer->appendStaffMessage($report, $staff, 'Internal diagnosis', 'internal', (string) Str::uuid(), 2);
        $payload = app(SupportCaseReadService::class)->customerPayload($report->fresh());
        self::assertCount(1, $payload['messages']);
        self::assertSame('Public answer', $payload['messages'][0]['text']);
        try {
            $writer->appendStaffMessage($report, $staff, 'Changed reply', 'customer', $id, 3);
            self::fail('Replays cannot replace the accepted reply.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }
        self::assertSame(2, $report->messages()->count());
        self::assertSame(3, (int) $report->fresh()->version);
    }

    public function test_unreadable_screenshot_does_not_admit_a_message_or_write_storage(): void
    {
        $owner = $this->owner();
        $report = $this->report(['user_id' => $owner->id]);
        $invalid = UploadedFile::fake()->createWithContent('screen.jpg', 'not an image');
        try {
            app(SupportCaseService::class)->appendLearnerMessage(
                $report, $owner, 'تفاصيل المشكلة', (string) Str::uuid(), $invalid
            );
            self::fail('Image admission must fail before message persistence.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
        self::assertSame(0, $report->messages()->count());
        self::assertSame(0, $report->attachments()->count());
        self::assertSame([], Storage::disk('feedback')->allFiles());
    }

    public function test_expired_support_case_keeps_its_screenshots_recoverable_when_cleanup_cannot_be_recorded(): void
    {
        $expired = $this->report(['status' => 'closed', 'retention_until' => now()->subMinute()]);
        $open = $this->report(['status' => 'reviewing', 'retention_until' => now()->subMinute()]);
        $unexpired = $this->report(['status' => 'resolved', 'retention_until' => now()->addMinute()]);
        $message = $this->message($expired, 'customer', 'Support answer');
        $paths = ['support/expired-first.jpg', 'support/expired-reply.jpg'];
        foreach ($paths as $index => $path) {
            Storage::disk('feedback')->put($path, 'synthetic screenshot');
            $expired->attachments()->create([
                'support_case_message_id' => $index === 1 ? $message->id : null,
                'disk' => 'feedback', 'path' => $path, 'mime_type' => 'image/jpeg', 'size_bytes' => 20, 'scan_status' => 'sanitized',
            ]);
        }
        $outage = new \RuntimeException('Synthetic cleanup ledger outage');
        $admissions = 0;
        AccountFileDeletion::creating(static function () use (&$admissions, $outage): void {
            if (++$admissions === 2) {
                throw $outage;
            }
        });

        try {
            Artisan::call('data:prune-operational', ['--limit' => 100]);
            self::fail('The cleanup ledger did not accept the screenshot.');
        } catch (\RuntimeException $exception) {
            self::assertSame($outage, $exception);
        }
        self::assertNotNull($expired->fresh());
        self::assertSame(2, $expired->attachments()->count());
        self::assertNotNull($message->fresh());
        self::assertSame(0, AccountFileDeletion::query()->count());
        Queue::assertNothingPushed();
        Storage::disk('feedback')->assertExists($paths);

        $this->artisan('data:prune-operational', ['--limit' => 100])->expectsOutputToContain('support_cases=1')->assertSuccessful();
        $this->artisan('data:prune-operational', ['--limit' => 100])->expectsOutputToContain('support_cases=0')->assertSuccessful();
        self::assertNull($expired->fresh());
        self::assertSame(0, $expired->attachments()->count());
        self::assertNull($message->fresh());
        self::assertNotNull($open->fresh());
        self::assertNotNull($unexpired->fresh());
        $ledger = AccountFileDeletion::query()->get();
        self::assertEqualsCanonicalizing($paths, $ledger->pluck('path')->all());
        Queue::assertPushed(DeleteAccountFile::class, 2);
        foreach ($ledger as $record) {
            (new DeleteAccountFile($record->id))->handle(app(StoredFileReferenceService::class));
            self::assertSame(AccountFileDeletion::STATUS_COMPLETED, $record->fresh()->status);
        }
        Storage::disk('feedback')->assertMissing($paths);
    }

    private function report(array $extra = []): FeedbackReport
    {
        return FeedbackReport::query()->create([
            'public_id' => (string) Str::ulid(), 'category' => 'bug', 'status' => 'new',
            'priority' => 'normal', 'message' => 'تفاصيل المشكلة كاملة', 'version' => 1, ...$extra,
        ]);
    }

    private function owner(string $role = 'client'): User
    {
        return User::query()->forceCreate([
            'name' => 'Support owner', 'email' => Str::uuid().'@rokn.test', 'role' => $role, 'active' => true,
        ]);
    }

    private function message(FeedbackReport $report, string $visibility, string $body): SupportCaseMessage
    {
        return $report->messages()->create([
            'public_id' => (string) Str::ulid(), 'author_type' => 'staff',
            'visibility' => $visibility, 'body' => $body,
        ]);
    }
}
