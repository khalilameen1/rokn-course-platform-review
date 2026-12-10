<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\FeedbackAttachment;
use App\Models\FeedbackReport;
use App\Services\ApiResponseService;
use App\Services\SupportCaseAttachmentDeliveryService;
use App\Services\SupportCaseReadService;
use App\Services\SupportCaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class FeedbackController extends Controller
{
    public function __construct(
        private readonly SupportCaseReadService $reads
    ) {}

    public function index(Request $request, ApiResponseService $responses): JsonResponse
    {
        $user = $request->user('api');
        $validated = $request->validate([
            'page' => 'nullable|integer|min:1|max:100000',
            'pagination_mode' => 'nullable|in:cursor',
            'status_scope' => 'nullable|in:open',
            'before_id' => 'nullable|integer|min:1|prohibited_unless:pagination_mode,cursor',
        ]);

        return $responses->success($this->reads->customerHistory(
            $user,
            (int) ($validated['page'] ?? 1),
            ($validated['pagination_mode'] ?? null) === 'cursor',
            isset($validated['before_id']) ? (int) $validated['before_id'] : null,
            $request->query('view') === 'summary',
            ($validated['status_scope'] ?? null) === 'open',
        ), 'تم تحميل الحالات');
    }

    public function show(
        Request $request,
        string $publicId,
        ApiResponseService $responses
    ): JsonResponse {
        $report = $this->reads->learnerCase($request->user('api'), $publicId);

        return $responses->success($request->query('view') === 'summary'
            ? $this->reads->customerSummary($report) : $this->reads->customerPayload($report), 'تم تحميل الحالة');
    }

    public function reply(
        Request $request,
        string $publicId,
        SupportCaseService $cases,
        ApiResponseService $responses
    ): JsonResponse {
        $this->ensureRequestIdentity($request);
        $validated = $request->validate([
            'client_request_id' => ['required', 'uuid'],
            'message' => ['required', 'string', 'max:'.config('learner_contracts.feedback_message.maximum_length')],
            'screenshot' => $this->screenshotRules(),
        ]);
        $user = $request->user('api');
        $report = $this->reads->learnerCase($user, $publicId);
        $cases->appendLearnerMessage(
            $report, $user, trim($validated['message']), $validated['client_request_id'], $request->file('screenshot')
        );

        return $responses->success($this->reads->customerPayload($report->fresh(), includeStaffReplies: false), 'تم إرسال الرد');
    }

    public function attachment(
        string $publicId,
        int $attachment,
        SupportCaseAttachmentDeliveryService $delivery
    ): Response {
        $report = FeedbackReport::query()->where('public_id', $publicId)->firstOrFail();
        $file = FeedbackAttachment::query()
            ->whereKey($attachment)
            ->where('feedback_report_id', $report->id)
            ->where('scan_status', 'sanitized')
            ->firstOrFail();
        $bytes = $delivery->bytes($file);
        $name = 'rokn-support-'.FeedbackReport::caseNumber($publicId)
            .'-'.$file->id.'.jpg';

        return response($bytes, 200, [
            'Content-Type' => (string) ($file->mime_type ?: 'image/jpeg'),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $name),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function screenshotRules(): array
    {
        $policy = config('learner_contracts.feedback_screenshot');

        return [
            'nullable', 'file', 'image',
            'min:'.$policy['min_kib'], 'max:'.$policy['max_kib'],
            'mimes:'.implode(',', array_keys($policy['formats'])),
            'mimetypes:'.implode(',', $policy['formats']),
            Rule::dimensions(['max_width' => $policy['max_width'], 'max_height' => $policy['max_height']]),
        ];
    }

    private function ensureRequestIdentity(Request $request): void
    {
        if ($request->filled('client_request_id')) {
            return;
        }
        $candidate = trim((string) $request->header('Idempotency-Key'));
        $request->merge([
            'client_request_id' => Str::isUuid($candidate) ? $candidate : (string) Str::uuid(),
        ]);
    }

}
