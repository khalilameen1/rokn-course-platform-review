<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\CertificateResource;
use App\Jobs\RecoverPendingCertificate;
use App\Models\Certificate;
use App\Models\Course;
use App\Services\ApiResponseService;
use App\Services\CertificateEligibilityService;
use App\Services\CertificateService;
use App\Support\CertificateHolderName;
use App\Support\DurableJobDispatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CertificateController extends Controller
{
    public function __construct(
        private readonly CertificateService $certificates,
        private readonly CertificateEligibilityService $eligibility,
        private readonly ApiResponseService $responses
    ) {}

    /**
     * List the authenticated user's certificates, optionally for one course.
     */
    public function index(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return $this->responses->error('سجّل الدخول أولًا', 401);
        }

        $validated = $request->validate(['course_id' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100',
            'shelf' => 'sometimes|boolean', 'course_ids' => 'sometimes|array|min:1|max:'.config('learner_contracts.certificate_shelf.course_ids_per_request'), 'course_ids.*' => 'integer|min:1|distinct']);
        // Revoked credentials stay in the owner's contract even though the
        // app does not render them as usable certificates. Omitting them made
        // the learning screen mistake a terminal credential for a course that
        // had never been issued and offer a second, impossible issue action.
        $query = Certificate::where('user_id', $user->id)
            ->when(isset($validated['course_id']), fn ($query) => $query->where('course_id', (int) $validated['course_id']))
            ->when(isset($validated['course_ids']), fn ($query) => $query->whereIntegerInRaw('course_id', $validated['course_ids']))
            ->orderBy('generated_at', 'desc')
            ->orderByDesc('id');
        $remaining = null;
        if ($request->boolean('shelf')) {
            $size = (int) ($validated['per_page'] ?? 50);
            $ids = (clone $query)->pluck('course_id');
            $remaining = $ids->slice($size)->values()->all();
            $query->whereIntegerInRaw('course_id', $ids->take($size));
        }
        $page = $remaining === null && isset($validated['per_page']) ? $query->simplePaginate((int) $validated['per_page']) : null;
        $certificates = $page?->getCollection() ?? $query->get();
        [$presentable, $unavailable] = $certificates->partition(
            static fn (Certificate $certificate): bool => $certificate->hasCompleteCredentialSnapshot()
        );
        $presentable->each(static fn (Certificate $certificate) => $certificate->setRelation('user', $user));

        return $this->responses->success(
            $presentable->values()->map(static fn (Certificate $certificate) => new CertificateResource(
                $certificate,
                // Inventory uses the recorded artifact. The single-course
                // status and public delivery still verify the actual file.
                isset($validated['course_id']) ? null : (
                    $certificate->hasRecordedArtifact()
                    && $certificate->recovery_failed_at === null
                    && ! filled($certificate->generation_lease_id)
                )
            )),
            'تم تحميل الشهادات',
            additional: [
                ...($remaining !== null ? ['remaining_course_ids' => $remaining] : []),
                ...($page ? ['next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null] : []),
                'unavailable_course_ids' => $unavailable
                    ->map(static fn (Certificate $certificate): int => (int) $certificate->course_id)
                    ->values()->all(),
            ]
        );
    }

    /**
     * Read an already-issued credential without producing side effects (RFC
     * 9110 safe method). A pending artifact is rendered by the job the issue
     * POST queued; a lost job is re-queued by the issue POST itself and by the
     * scheduled certificates:recover-pending command, never by this read.
     */
    public function show($courseId): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return $this->responses->error('سجّل الدخول أولًا', 401);
        }

        $certificate = Certificate::query()
            ->where('user_id', $user->id)
            ->where('course_id', $courseId)
            ->first();
        $certificate?->setRelation('user', $user);
        if (! $certificate) {
            return $this->responses->error('لم تصدر الشهادة بعد', 404, null, ['code' => 'certificate_not_issued']);
        }
        if (! $certificate->isActiveCredential()) {
            return $this->responses->error('هذه الشهادة ملغاة', 410, null, ['code' => 'certificate_revoked']);
        }
        if (! $certificate->hasCompleteCredentialSnapshot()) {
            return $this->invalidSnapshotResponse();
        }
        if (! $certificate->hasStoredArtifact()) {
            return $this->pendingResponse($certificate);
        }

        return $this->responses->success(new CertificateResource($certificate, true), 'تم تحميل الشهادة');
    }

    /** Issue a new certificate or recover its pending artifact. */
    public function issue(Request $request, $courseId): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return $this->responses->error('سجّل الدخول أولًا', 401);
        }

        $certificate = Certificate::where('user_id', $user->id)
            ->where('course_id', $courseId)
            ->first();
        $certificate?->setRelation('user', $user);

        if ($certificate) {
            if (! $certificate->isActiveCredential()) {
                return $this->responses->error('هذه الشهادة ملغاة', 410, null, ['code' => 'certificate_revoked']);
            }
            if (! $certificate->hasCompleteCredentialSnapshot()) {
                return $this->invalidSnapshotResponse();
            }
            if (! $certificate->hasStoredArtifact()) {
                return $this->pendingResponse($certificate, requestRecovery: true);
            }

            return $this->responses->success(new CertificateResource($certificate, true), 'تم تحميل الشهادة');
        }

        $course = Course::find($courseId);
        if (! $course) {
            return $this->responses->error('الكورس غير متاح', 404);
        }

        $eligibility = $this->eligibility->for($user, $course);
        if ($refusal = $this->issuanceRefusal($eligibility, (int) $courseId)) {
            return $refusal;
        }

        $request->validate([
            'holder_name' => ['required', 'string', 'max:'.CertificateHolderName::maximumLength()],
        ]);
        $holderName = CertificateHolderName::fromInput($request->input('holder_name'));
        if ($holderName === null) {
            return $this->responses->error('اكتب اسمك الثلاثي بالعربي', 422, null, ['code' => 'certificate_holder_name_invalid']);
        }

        $certificate = $this->certificates->generate(
            $user,
            $course,
            $holderName,
            false
        );

        if (! $certificate) {
            // The immutable credential row is committed before rendering its
            // image. A renderer/storage interruption is therefore pending
            // work, not a failed issue action, and a retry must reuse it.
            $pending = Certificate::query()
                ->where('user_id', $user->id)
                ->where('course_id', $courseId)
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->whereNotNull('public_id')
                ->whereNotNull('holder_name')
                ->whereNotNull('course_name')
                ->whereNotNull('certificate_text_template_key')
                ->whereNotNull('certificate_text')
                ->first();
            if ($pending && ! $pending->hasStoredArtifact()) {
                return $this->pendingResponse($pending, requestRecovery: true);
            }

            $current = Course::find($courseId);
            if (! $current) {
                return $this->responses->error('الكورس غير متاح', 404);
            }
            if ($refusal = $this->issuanceRefusal($this->eligibility->for($user, $current), (int) $courseId)) {
                return $refusal;
            }

            return $this->responses->error("تعذّر إصدار الشهادة الآن\nحاول مرة أخرى", 500);
        }

        if (! $certificate->hasStoredArtifact()) {
            return $this->pendingResponse($certificate, requestRecovery: true);
        }

        return $this->responses->success(new CertificateResource($certificate, true), 'تم إصدار الشهادة');
    }

    /** @param array{included:bool,available:bool,reason:string} $eligibility */
    private function issuanceRefusal(array $eligibility, int $courseId): ?JsonResponse
    {
        if ($eligibility['reason'] === 'entitlement_inactive') {
            return $this->responses->error('هذا الكورس غير مضاف إلى حسابك', 403);
        }
        if (! $eligibility['included']) {
            return $this->responses->error('الشهادة غير متاحة ضمن اشتراكك الحالي', 402, [
                'learning_access' => true,
                'certificate_available' => false,
                'upgrade_endpoint' => "/api/v1/courses/{$courseId}/full-track-upgrade",
            ], ['code' => 'certificate_upgrade_required']);
        }
        if ($eligibility['reason'] === 'financial_review') {
            return $this->responses->error("إصدار الشهادة متوقف مؤقتًا\nنعالج عملية الدفع المرتبطة بها", 409, null, ['code' => 'certificate_financial_review_required']);
        }
        if ($eligibility['reason'] === 'course_unavailable') {
            return $this->responses->error('الكورس غير متاح', 404);
        }
        if (! $eligibility['available']) {
            return $this->responses->error("أكمل المطلوب أولًا\nثم اطلب الشهادة", 403, null, ['code' => 'certificate_'.$eligibility['reason']]);
        }

        return null;
    }

    private function queueGeneration(Certificate $certificate): void
    {
        try {
            DurableJobDispatch::afterCommit(
                new RecoverPendingCertificate((int) $certificate->id)
            );
        } catch (\Throwable $exception) {
            // The pending row is the durable recovery marker. The scheduled
            // recovery command will enqueue it after a transient queue outage,
            // so an already accepted issue action must not become a false 500.
            report($exception);
        }
    }

    private function invalidSnapshotResponse(): JsonResponse
    {
        return $this->responses->error("تعذّر تحميل الشهادة الآن\nتواصل مع الدعم", 409, null, ['code' => 'certificate_snapshot_invalid']);
    }

    /**
     * A stable non-null contract lets mobile distinguish accepted background
     * work from a failed issue request and poll the read endpoint safely.
     * Only an explicit issue POST can request recovery when due.
     */
    private function pendingResponse(Certificate $certificate, bool $requestRecovery = false): JsonResponse
    {
        $courseId = (int) $certificate->course_id;
        $retryAt = $certificate->scheduledArtifactRetryAt();
        $secondsUntilRetry = $retryAt === null ? null : $retryAt->getTimestamp() - now()->getTimestamp();
        if ($requestRecovery && ($secondsUntilRetry === null || $secondsUntilRetry <= 0)) {
            $this->queueGeneration($certificate);
        }
        $pollAfter = match (true) {
            $secondsUntilRetry === null => 3,
            $secondsUntilRetry > 0 => max(3, $secondsUntilRetry),
            default => 30,
        };

        return $this->responses->success([
            'public_id' => (string) $certificate->public_id,
            'course_id' => $courseId,
            'status' => $retryAt === null ? 'generating' : 'retry_scheduled',
            'ready' => false,
            'poll_after_seconds' => $pollAfter,
            'can_retry' => $certificate->canRetryPendingArtifact(),
            'retry_scheduled_at' => $retryAt?->toIso8601String(),
            'status_endpoint' => "/api/v1/certificates/{$courseId}",
            'certificate' => (new CertificateResource($certificate, false))->resolve(),
        ], $retryAt === null ? 'نجهّز شهادتك الآن' : 'سنعيد تجهيز الشهادة تلقائيًا', 202, ['code' => 'certificate_generating'])
            ->header('Retry-After', (string) $pollAfter);
    }
}
