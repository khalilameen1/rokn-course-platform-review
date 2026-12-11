<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DeliverReportMessage;
use App\Jobs\ProcessInternalSignal;
use App\Models\FeedbackReport;
use App\Models\InternalSignal;
use App\Services\InternalSignalHandler;
use Illuminate\Http\Client\Request;
use App\Models\User;
use App\Services\ChatwootReports;
use App\Services\ChatwootSupport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReportConversationTest extends TestCase
{
    use RefreshDatabase;

    public function test_case_remains_readable_and_replyable_when_staff_channel_is_unavailable(): void
    {
        config(['services.chatwoot.url' => 'https://support.example.test', 'services.chatwoot.account_id' => 7,
            'services.chatwoot.report_inbox_id' => 9]);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['*/conversations/32/messages*' => Http::sequence()
            ->pushStatus(503)
            ->push(['meta' => ['contact' => ['id' => 19]], 'payload' => [[
                'id' => 41, 'conversation_id' => 32, 'inbox_id' => 9, 'message_type' => 1,
                'private' => false, 'created_at' => time(), 'content' => 'رد الدعم بعد رجوع القناة',
            ]]])]);
        $user = User::query()->forceCreate(['role' => 'client', 'active' => true]);
        DB::table('chatwoot_contacts')->insert(['user_id' => $user->id, 'account' => app(ChatwootSupport::class)->account(),
            'contact_id' => 19, 'verified_at' => now()]);
        $report = FeedbackReport::create(['public_id' => (string) Str::ulid(), 'user_id' => $user->id,
            'category' => 'bug', 'status' => 'reviewing', 'priority' => 'normal', 'message' => 'تفاصيل البلاغ الأصلي']);
        DB::table('report_conversations')->insert(['report_id' => $report->id, 'account_key' => app(ChatwootReports::class)->accountKey(),
            'inbox_id' => 9, 'conversation_id' => 32]);
        $this->withToken($user->generateApiToken());
        $url = '/api/v1/feedback/'.$report->public_id;
        $this->postJson($url.'/messages', ['client_request_id' => (string) Str::uuid(), 'message' => 'رد محفوظ قبل العطل'])->assertOk();

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.message', 'تفاصيل البلاغ الأصلي')
            ->assertJsonPath('data.support_replies_unavailable', true)
            ->assertJsonPath('data.messages.0.text', 'رد محفوظ قبل العطل');
        $this->postJson($url.'/messages', ['client_request_id' => (string) Str::uuid(), 'message' => 'رد جديد وقت العطل'])
            ->assertOk()->assertJsonPath('data.messages.1.text', 'رد جديد وقت العطل')->assertJsonMissingPath('data.support_replies_unavailable');
        Http::assertSentCount(1);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.support_replies_unavailable')
            ->assertJsonCount(3, 'data.messages')->assertJsonFragment(['text' => 'رد الدعم بعد رجوع القناة']);
        Http::assertSentCount(2);
    }

    public function test_each_notification_loads_only_its_own_public_replies_and_webhook_retries_notify_once(): void
    {
        config(['services.chatwoot.url' => 'https://support.example.test', 'services.chatwoot.account_id' => 7,
            'services.chatwoot.report_inbox_id' => 9, 'services.chatwoot.report_webhook_secret' => 'inbox-secret']);
        $user = User::query()->forceCreate(['role' => 'client', 'active' => true]);
        $token = $user->generateApiToken();
        DB::table('chatwoot_contacts')->insert(['user_id' => $user->id, 'account' => app(ChatwootSupport::class)->account(),
            'contact_id' => 19, 'verified_at' => now()]);
        $reports = [];
        foreach ([32, 33] as $id) {
            $report = FeedbackReport::create(['public_id' => (string) Str::ulid(), 'user_id' => $user->id,
                'category' => 'bug', 'status' => 'new', 'priority' => 'normal', 'message' => 'بلاغ']);
            DB::table('report_conversations')->insert(['report_id' => $report->id, 'account_key' => app(ChatwootReports::class)->accountKey(),
                'inbox_id' => 9, 'conversation_id' => $id]);
            $reports[$id] = $report;
        }
        Http::preventStrayRequests();
        $msg = ['conversation_id' => 32, 'inbox_id' => 9, 'message_type' => 1, 'created_at' => time()];
        Http::fake(['*/conversations/32/messages*' => Http::response(['meta' => ['contact' => ['id' => 19]], 'payload' => [
            $msg + ['id' => 41, 'private' => false, 'content' => 'جواب البلاغ الأول', 'attachments' => [
                ['id' => 1, 'file_type' => 'file', 'data_url' => 'https://support.example.test/guide.pdf'],
            ]],
            $msg + ['id' => 42, 'private' => true, 'content' => 'ملاحظة داخلية'],
        ]])]);
        $this->withToken($token)->getJson('/api/v1/feedback/'.$reports[32]->public_id)->assertOk()
            ->assertJsonPath('data.messages.0.attachments.0.id', 'chatwoot-1')->assertJsonPath('data.messages.0.attachments.0.name', 'guide.pdf')
            ->assertJsonCount(1, 'data.messages')->assertJsonPath('data.messages.0.text', 'جواب البلاغ الأول');
        $other = User::query()->forceCreate(['role' => 'client', 'active' => true]);
        $this->app['auth']->forgetGuards();
        $this->withToken($other->generateApiToken())->getJson('/api/v1/feedback/'.$reports[32]->public_id)->assertNotFound();
        Http::assertSentCount(1);
        \Illuminate\Support\Facades\Queue::fake();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/feedback/'.$reports[32]->public_id.'/messages', [
            'client_request_id' => (string) Str::uuid(), 'message' => 'الخصم حصل مرة واحدة',
        ])->assertOk()->assertJsonPath('data.messages.0.text', 'الخصم حصل مرة واحدة');
        Http::assertSentCount(1);
        $event = ['event' => 'message_created', 'message_type' => 'outgoing', 'private' => false, 'account' => ['id' => 7],
            'inbox' => ['id' => 9], 'conversation' => ['id' => 32], 'id' => 41];
        $this->hook($event, 'wrong')->assertForbidden();
        $this->hook([...$event, 'private' => true])->assertNoContent();
        $this->assertDatabaseCount('report_reply_receipts', 0);
        $this->hook($event)->assertNoContent();
        $this->hook($event)->assertNoContent();
        $this->assertDatabaseCount('report_reply_receipts', 1);
        self::assertSame('reviewing', $reports[32]->fresh()->status);
        self::assertSame('new', $reports[33]->fresh()->status);
        self::assertSame(1, $reports[32]->events()->where('event_type', 'staff_replied')->count());
    }

    public function test_report_creation_and_delivery_release_transactions_and_reconcile_a_lost_receipt(): void
    {
        [$report, $account] = $this->linkedFixture(32, false);
        Queue::fake();
        $this->withToken($report->user->generateApiToken())
            ->postJson('/api/v1/feedback/'.$report->public_id.'/messages', [
                'client_request_id' => (string) Str::uuid(), 'message' => 'رسالة تحتاج توصيل',
            ])->assertOk();
        $message = $report->messages()->sole();
        $source = 'rokn-'.$message->public_id;
        $level = DB::transactionLevel();
        $remote = ['id' => 41, 'conversation_id' => 32, 'source_id' => $source];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($report, $account, $message, $source, $remote, $level) {
            self::assertSame($level, DB::transactionLevel());
            return match ([$request->method(), strtok($request->url(), '?')]) {
                ['GET', $account.'/inboxes/9'] => Http::response(['channel_type' => 'Channel::Api', 'lock_to_single_conversation' => true]),
                ['POST', $account.'/conversations'] => Http::response(['id' => 32, 'inbox_id' => 9,
                    'meta' => ['sender' => ['id' => 19]], 'custom_attributes' => ['rokn_report' => $report->public_id]]),
                ['POST', $account.'/conversations/32/messages'] => (function () use ($message, $request, $source) {
                    self::assertNotNull($message->fresh()->chatwoot_attempted_at);
                    self::assertSame($source, $request['source_id']);
                    return Http::response(null, 503);
                })(),
                ['GET', $account.'/conversations/32/messages'] => Http::response(['meta' => ['contact' => ['id' => 19]], 'payload' => [$remote]]),
                default => throw new \LogicException('Unexpected mock request'),
            };
        });
        $job = new DeliverReportMessage($message->id);
        try {
            $job->handle(app(ChatwootReports::class));
            self::fail('The first send did not return a receipt.');
        } catch (\Illuminate\Http\Client\RequestException) {
            self::assertNull($message->fresh()->chatwoot_message_id);
        }
        $job->handle(app(ChatwootReports::class));
        $job->handle(app(ChatwootReports::class));
        self::assertSame(41, $message->fresh()->chatwoot_message_id);
        Http::assertSentCount(4);
    }

    public function test_expired_thread_is_queued_durably_and_provider_failure_does_not_stop_pruning(): void
    {
        [$report, $account] = $this->linkedFixture(32);
        $report->update(['status' => 'closed', 'retention_until' => now()->subMinute()]);
        $second = FeedbackReport::create(['public_id' => (string) Str::ulid(),
            'category' => 'bug', 'status' => 'closed', 'priority' => 'normal', 'message' => 'بلاغ تاني',
            'retention_until' => now()->subMinute()]);
        $level = DB::transactionLevel();
        Http::preventStrayRequests();
        $attempt = 0;
        Http::fake(function (Request $request) use ($account, $level, &$attempt) {
            self::assertSame($level, DB::transactionLevel());
            self::assertSame($account.'/conversations/32', $request->url());
            self::assertSame('DELETE', $request->method());

            return Http::response(null, ++$attempt === 1 ? 503 : 404);
        });
        Queue::fake();
        $this->artisan('data:prune-operational', ['--limit' => 100, '--max-seconds' => 0])
            ->expectsOutputToContain('support_cases=2')->assertSuccessful();
        self::assertNull($report->fresh());
        self::assertNull($second->fresh());
        Http::assertNothingSent();
        $signal = InternalSignal::query()->where('type', ChatwootReports::DELETE_THREAD_SIGNAL)->sole();
        Queue::assertPushed(ProcessInternalSignal::class, fn ($job) => $job->signalId === $signal->id && $job->queue === 'operations');
        $job = new ProcessInternalSignal($signal->id, $signal->type);
        $job->handle(app(InternalSignalHandler::class));
        self::assertSame(InternalSignal::STATUS_PENDING, $signal->fresh()->status);
        $this->travelTo($signal->fresh()->available_at->addSecond());
        $job->handle(app(InternalSignalHandler::class));
        self::assertSame(InternalSignal::STATUS_HANDLED, $signal->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_full_history_keeps_public_details_and_isolates_failed_provider_pages(): void
    {
        [$first] = $this->linkedFixture(32);
        [$second] = $this->linkedFixture(33, learner: $first->user);
        Http::preventStrayRequests();
        Http::fake(['*/conversations/32/messages*' => Http::failedConnection(),
            '*/conversations/33/messages*' => Http::response(['meta' => ['contact' => ['id' => 19]], 'payload' => [[
                'id' => 42, 'conversation_id' => 33, 'inbox_id' => 9, 'message_type' => 1,
                'private' => false, 'content' => 'جواب البلاغ التاني', 'created_at' => time(),
            ]]])]);
        $this->withToken($first->user->generateApiToken())->getJson('/api/v1/feedback?view=summary')->assertOk()
            ->assertJsonCount(2, 'data.items');
        Http::assertNothingSent();
        $this->getJson('/api/v1/feedback')->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.public_id', $second->public_id)
            ->assertJsonPath('data.items.0.messages.0.text', 'جواب البلاغ التاني')
            ->assertJsonPath('data.items.1.public_id', $first->public_id)
            ->assertJsonPath('data.items.1.support_replies_unavailable', true)
            ->assertJsonPath('data.items.1.messages', []);
    }

    public function test_open_report_summaries_exclude_closed_and_other_learners_before_any_notification(): void
    {
        [$open] = $this->linkedFixture(32);
        [$closed] = $this->linkedFixture(33, learner: $open->user);
        $closed->update(['status' => 'resolved']);
        [$other] = $this->linkedFixture(34);
        Http::preventStrayRequests();
        Http::fake([]);
        $url = '/api/v1/feedback?status_scope=open&view=summary&pagination_mode=cursor';
        $this->getJson($url)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($open->user->generateApiToken())->getJson($url)->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.public_id', $open->public_id)
            ->assertJsonMissingPath('data.items.0.messages')->assertJsonPath('data.pagination.next_before_id', null)
            ->assertJsonMissing(['public_id' => $other->public_id]);
        Http::assertNothingSent();
    }

    private function linkedFixture(int $conversation, bool $linked = true, ?User $learner = null): array
    {
        config(['services.chatwoot' => [
            'url' => 'https://support.example.test', 'account_id' => 7, 'api_token' => 'fixture-token',
            'website_token' => 'fixture-site', 'identity_secret' => 'fixture-hmac', 'report_inbox_id' => 9,
        ]]);
        $account = app(ChatwootSupport::class)->account();
        if (! $learner) {
            $learner = User::query()->forceCreate(['role' => 'client', 'active' => true]);
            DB::table('chatwoot_contacts')->insert(['user_id' => $learner->id, 'account' => $account,
                'contact_id' => 19, 'verified_at' => now()]);
        }
        $report = FeedbackReport::create(['public_id' => (string) Str::ulid(), 'user_id' => $learner->id,
            'category' => 'bug', 'status' => 'new', 'priority' => 'normal', 'message' => 'تفاصيل محفوظة']);
        if ($linked) {
            DB::table('report_conversations')->insert(['report_id' => $report->id, 'account_key' => app(ChatwootReports::class)->accountKey(),
                'inbox_id' => 9, 'conversation_id' => $conversation]);
        }

        return [$report, $account];
    }

    private function hook(array $event, string $key = 'inbox-secret'): \Illuminate\Testing\TestResponse
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();

        return $this->call('POST', '/api/integrations/chatwoot/reports', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CHATWOOT_TIMESTAMP' => $timestamp,
            'HTTP_X_CHATWOOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $key),
        ], $body);
    }
}
