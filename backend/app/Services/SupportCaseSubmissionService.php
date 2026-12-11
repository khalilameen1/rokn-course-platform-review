<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\CoachMessageLimits;
use App\Models\CourseChatTurn;
use App\Models\FeedbackReport;
use App\Models\ProjectFeedbackMessage;
use App\Models\User;
use App\Support\DeterministicUuid;
use App\Support\PrivacyFingerprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Moderation reports from course discussions and public portfolios. */
final class SupportCaseSubmissionService
{
    public function __construct(
        private readonly SupportCaseService $cases
    ) {}

    public function reportAiContent(User $user, array $validated): FeedbackReport
    {
        return DB::transaction(function () use ($validated, $user): FeedbackReport {
            User::query()->whereKey($user->id)->where('active', true)->lockForUpdate()->firstOrFail();
            if ($validated['scope'] === 'course_chat') {
                $turn = CourseChatTurn::query()->where('user_id', $user->id)
                    ->where('course_id', $validated['course_id'])
                    ->where('client_request_id', $validated['client_request_id'])->firstOrFail();
                $answer = trim((string) $turn->answer);
                $courseId = (int) $turn->course_id;
                $identity = (string) $turn->public_id;
                $context = ['scope' => 'course_chat', 'turn_id' => $identity,
                    'client_request_id' => (string) $turn->client_request_id];
            } else {
                $message = ProjectFeedbackMessage::query()->where('public_id', $validated['message_id'])
                    ->where('role', 'assistant')->whereHas('thread', fn ($query) => $query
                    ->where('user_id', $user->id)->where('public_id', $validated['thread_id']))
                    ->with('thread')->firstOrFail();
                $thread = $message->getRelation('thread');
                $answer = trim((string) $message->body);
                $courseId = (int) $thread->course_id;
                $identity = (string) $message->public_id;
                $context = ['scope' => 'project_feedback', 'thread_id' => (string) $thread->public_id,
                    'message_id' => $identity];
            }
            abort_if($answer === '', 422, 'لا يوجد رد للإبلاغ عنه');
            $hash = hash('sha256', 'ai-report|'.$user->id.'|'.$validated['scope'].'|'.$identity);
            // Existing report receipts use a fixed variant nibble for idempotency.
            $requestId = DeterministicUuid::fromSha256(substr_replace($hash, 'a', 16, 1));
            $existing = FeedbackReport::query()->where('client_request_id', $requestId)->first();
            if ($existing) {
                return $existing;
            }
            $body = "إبلاغ عن رد بالذكاء الاصطناعي\n"
                .(trim((string) ($validated['reason'] ?? '')) ?: 'رد غير مناسب أو غير دقيق')
                ."\n\nالرد المبلّغ عنه:\n".mb_substr($answer, 0, CoachMessageLimits::MAX_ANSWER_CHARACTERS);
            $report = FeedbackReport::query()->create([
                'public_id' => (string) Str::ulid(), 'client_request_id' => $requestId,
                'request_fingerprint' => $hash, 'user_id' => $user->id,
                'course_id' => $courseId, 'category' => 'course_content',
                'status' => 'new', 'priority' => 'high', 'message' => $body,
                'screen_key' => 'ai_content_report', 'context' => ['ai_content' => $context],
                'first_response_due_at' => $this->cases->firstResponseDueAt('high'),
                'retention_until' => now()->addDays(max(30, (int) config('retention.support_cases_days', 365))),
            ]);
            $this->cases->event($report, $user->id, 'created', null, 'new');
            $this->cases->appendLearnerMessage($report, $user, $body, $requestId);

            return $report;
        }, 3);
    }

    /**
     * A visitor's report about a public portfolio. A short duplicate window
     * absorbs back/refresh without suppressing later reports.
     *
     * @param  array{message:string, email?:?string}  $validated
     */
    public function reportPublicPortfolio(string $slug, array $validated, ?string $ip, ?string $userAgent): void
    {
        $fingerprint = hash_hmac('sha256', implode('|', [
            $slug, trim($validated['message']), (string) $ip,
        ]), (string) config('app.key'));
        DB::transaction(function () use ($validated, $slug, $fingerprint, $ip, $userAgent): void {
            $owner = User::query()->where('portfolio_slug', $slug)->lockForUpdate()->firstOrFail();
            if (FeedbackReport::query()->where('request_fingerprint', $fingerprint)
                ->where('created_at', '>=', now()->subMinutes(10))->exists()) {
                return;
            }
            $report = FeedbackReport::query()->create([
                'public_id' => (string) Str::ulid(),
                'client_request_id' => (string) Str::uuid(),
                'request_fingerprint' => $fingerprint,
                'requester_email' => isset($validated['email']) ? strtolower(trim($validated['email'])) : null,
                'category' => 'course_content',
                'status' => 'new',
                'priority' => 'high',
                'message' => trim($validated['message']),
                'screen_key' => 'public_portfolio_report',
                'platform' => 'web',
                'locale' => 'ar',
                'context' => ['portfolio_owner_id' => $owner->id, 'portfolio_slug' => $slug],
                'ip_hash' => PrivacyFingerprint::make($ip),
                'user_agent' => PrivacyFingerprint::make($userAgent),
                'first_response_due_at' => $this->cases->firstResponseDueAt('high'),
                'retention_until' => now()->addDays(max(30, (int) config('retention.support_cases_days', 365))),
            ]);
            $this->cases->event($report, null, 'created', null, 'new');
        }, 3);
    }

}
