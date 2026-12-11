<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FeedbackReport;
use App\Models\SupportCaseMessage;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final readonly class ChatwootReports
{
    public function __construct(private ChatwootSupport $support) {}

    public const DELETE_THREAD_SIGNAL = 'support.chatwoot_thread.delete';

    public function hasThread(FeedbackReport $report): bool
    {
        return DB::table('report_conversations')->where('report_id', $report->id)->exists();
    }

    public function staffUrl(FeedbackReport $report, bool $canCreate): string
    {
        $id = $this->linkedConversation($report);
        if ($id === null) {
            abort_unless($canCreate, 403);
            $id = $this->conversation($report);
        }

        return rtrim(config('services.chatwoot.url'), '/').'/app/accounts/'.config('services.chatwoot.account_id').'/conversations/'.$id;
    }

    private function linkedConversation(FeedbackReport $report): ?int
    {
        $link = DB::table('report_conversations')->where('report_id', $report->id)->first();
        if (! $link) {
            return null;
        }
        abort_unless($link->account_key === $this->accountKey() && (int) $link->inbox_id === (int) config('services.chatwoot.report_inbox_id'), 503);

        return (int) $link->conversation_id;
    }

    public function withReportLock(int $reportId, Closure $operation): mixed
    {
        return Cache::lock('chatwoot:report:'.$reportId, 120)->get($operation);
    }

    public function conversation(FeedbackReport $report): int
    {
        if ($id = $this->linkedConversation($report)) {
            return $id;
        }

        $id = $this->withReportLock((int) $report->id, function () use ($report): int {
            $report = FeedbackReport::query()->findOrFail($report->id);
            if ($id = $this->linkedConversation($report)) {
                return $id;
            }

            $inbox = (int) config('services.chatwoot.report_inbox_id');
            abort_unless($inbox > 0 && $report->user, 503);
            $contact = $this->support->verifiedContactId($report->user);

            return $this->support->withContactLock((int) $report->user_id, fn () => $this->createConversation($report, $inbox, $contact));
        });
        abort_if($id === false, 503);

        return $id;
    }

    private function createConversation(FeedbackReport $report, int $inbox, int $contact): int
    {
        abort_unless($report->user()->exists(), 503);
        // A dedicated contact-inbox per report makes a repeated create return the same thread.
        $settings = $this->client()->get("inboxes/$inbox")->throw()->json();
        abort_unless(($settings['channel_type'] ?? '') === 'Channel::Api' && ($settings['lock_to_single_conversation'] ?? null) === true, 503);
        $thread = $this->client()->post('conversations', [
            'contact_id' => $contact,
            'inbox_id' => $inbox,
            'source_id' => hash_hmac('sha256', 'report:'.$report->public_id, config('app.key')),
            'custom_attributes' => array_filter([
                'rokn_report' => $report->public_id,
                'rokn_order' => $report->order_id,
                'rokn_course' => $report->course_id,
                'rokn_app_version' => $report->app_version,
            ], static fn ($value) => $value !== null),
        ])->throw()->json();
        $id = (int) ($thread['id'] ?? 0);
        abort_unless($id > 0 && (int) ($thread['inbox_id'] ?? 0) === $inbox
            && (int) data_get($thread, 'meta.sender.id') === $contact
            && data_get($thread, 'custom_attributes.rokn_report') === $report->public_id, 503);
        DB::transaction(function () use ($report, $inbox, $id): void {
            FeedbackReport::query()->lockForUpdate()->findOrFail($report->id);
            DB::table('report_conversations')->insert([
                'report_id' => $report->id, 'account_key' => $this->accountKey(), 'inbox_id' => $inbox, 'conversation_id' => $id,
            ]);
        }, 3);

        return $id;
    }

    public function deliver(SupportCaseMessage $message): void
    {
        $delivered = Cache::lock('chatwoot:message:'.$message->id, 180)->get(function () use ($message): void {
            $message = SupportCaseMessage::query()->find($message->id);
            if (! $message || $message->chatwoot_message_id || $message->author_type !== SupportCaseMessage::AUTHOR_LEARNER
                || ! $message->report?->user) {
                return;
            }
            $id = $this->conversation($message->report);
            $source = 'rokn-'.$message->public_id;
            $remote = null;
            if ($message->chatwoot_attempted_at) {
                // Reconcile a lost response before sending again.
                foreach ($this->messages($id, $message->report) as $candidate) {
                    if (($candidate['source_id'] ?? null) === $source) {
                        $remote = $candidate;
                        break;
                    }
                }
            }
            if (! $remote) {
                $client = $this->client();
                foreach ($message->attachments as $attachment) {
                    $client->attach('attachments[]', app(SupportCaseAttachmentDeliveryService::class)->bytes($attachment), 'screenshot.jpg', ['Content-Type' => 'image/jpeg']);
                }
                // Commit the attempt before sending so a worker restart can reconcile it.
                if (! SupportCaseMessage::query()->whereKey($message->id)->update(['chatwoot_attempted_at' => now()])) {
                    return;
                }
                $remote = $client->post("conversations/$id/messages", [
                    'message_type' => 'incoming', 'content' => $message->body, 'source_id' => $source,
                ])->throw()->json();
            }
            abort_unless((int) ($remote['id'] ?? 0) > 0 && (int) ($remote['conversation_id'] ?? 0) === $id && ($remote['source_id'] ?? '') === $source, 503);
            SupportCaseMessage::query()->whereKey($message->id)->whereNull('chatwoot_message_id')
                ->update(['chatwoot_message_id' => $remote['id']]);
        });
        abort_if($delivered === false, 503);
    }

    /** @return array<int, Response|\Throwable> */
    public function firstReplyPages(array $reportIds): array
    {
        $links = DB::table('report_conversations')->whereIn('report_id', $reportIds)
            ->where('account_key', $this->accountKey())
            ->where('inbox_id', (int) config('services.chatwoot.report_inbox_id'))->get();
        if ($links->isEmpty()) {
            return [];
        }

        return Http::pool(function (Pool $pool) use ($links): void {
            foreach ($links as $link) {
                $this->client($pool->as((string) $link->report_id))
                    ->get("conversations/{$link->conversation_id}/messages", ['after' => 0]);
            }
        }, concurrency: 5);
    }

    public function staffReplies(FeedbackReport $report, Response|\Throwable|null $firstPage = null): array
    {
        $link = DB::table('report_conversations')->where('report_id', $report->id)->first();
        if (! $link) {
            return [];
        }
        abort_unless($link->account_key === $this->accountKey() && (int) $link->inbox_id === (int) config('services.chatwoot.report_inbox_id'), 503);
        if ($firstPage instanceof \Throwable) {
            throw $firstPage;
        }
        $replies = [];
        foreach ($this->messages((int) $link->conversation_id, $report, $firstPage) as $item) {
            if (($item['private'] ?? true) !== false || ($item['message_type'] ?? null) !== 1 || (int) ($item['inbox_id'] ?? 0) !== (int) $link->inbox_id) {
                continue;
            }
            $attachments = [];
            foreach ($item['attachments'] ?? [] as $file) {
                if (empty($file['id']) || ! str_starts_with((string) ($file['data_url'] ?? ''), 'https://')) {
                    continue;
                }
                $attachments[] = [
                    'id' => 'chatwoot-'.$file['id'], 'url' => $file['data_url'], 'name' => rawurldecode(basename((string) parse_url($file['data_url'], PHP_URL_PATH))) ?: 'مرفق من الدعم',
                    'mime' => ($file['file_type'] ?? '') === 'image' ? 'image/*' : 'application/octet-stream', 'size' => (int) ($file['file_size'] ?? 0),
                    'expires_at' => now()->addMinutes(15)->toIso8601String(),
                ];
            }
            $replies[] = [
                'public_id' => 'chatwoot-'.$item['id'], 'author' => 'support', 'text' => $item['content'] ?: 'مرفق من الدعم',
                'attachments' => $attachments, 'has_attachment' => $attachments !== [],
                'created_at' => CarbonImmutable::createFromTimestampUTC($item['created_at'])->toIso8601String(),
            ];
        }

        return $replies;
    }

    private function messages(int $conversation, FeedbackReport $report, ?Response $firstPage = null): \Generator
    {
        $contact = (int) DB::table('chatwoot_contacts')->where('user_id', $report->user_id)
            ->where('account', $this->support->account())->value('contact_id');
        abort_unless($contact > 0, 503);
        $after = 0;
        do {
            $response = ($firstPage ?? $this->client()->get("conversations/$conversation/messages", ['after' => $after]))->throw();
            $firstPage = null;
            $page = $response->json('payload');
            abort_unless((int) $response->json('meta.contact.id') === $contact && is_array($page), 503);
            foreach ($page as $message) {
                abort_unless((int) $message['id'] > $after && (int) $message['conversation_id'] === $conversation, 503);
                $after = (int) $message['id'];
                yield $message;
            }
        } while (count($page) === 100);
    }

    public function recordThreadDeletion(int $reportId): void
    {
        $link = DB::table('report_conversations')->where('report_id', $reportId)->first();
        if ($link) {
            app(InternalSignalService::class)->record(self::DELETE_THREAD_SIGNAL, (string) $reportId, [
                'account_key' => $link->account_key, 'conversation_id' => (int) $link->conversation_id,
            ], 'feedback_report', $reportId);
        }
    }

    public function deleteThread(string $accountKey, int $conversationId): void
    {
        abort_unless($conversationId > 0 && $accountKey === $this->accountKey() && config('services.chatwoot.api_token'), 503);
        $response = $this->client()->delete("conversations/$conversationId");
        if (! $response->notFound()) {
            $response->throw();
        }
    }

    public function accountKey(): string
    {
        return hash('sha256', $this->support->account());
    }

    private function client(?PendingRequest $request = null): PendingRequest
    {
        return ($request ?? Http::acceptJson())->baseUrl($this->support->account())->acceptJson()->withHeaders([
            'api_access_token' => config('services.chatwoot.api_token'),
        ])->connectTimeout(2)->timeout(10);
    }
}
