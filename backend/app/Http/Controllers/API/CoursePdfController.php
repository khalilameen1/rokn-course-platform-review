<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\Course;
use App\Models\CoursePdf;
use App\Models\User;
use App\Services\ApiResponseService;
use App\Services\CourseAttachmentService;
use App\Services\CourseModuleAccessService;
use App\Services\CourseRevisionResolver;
use App\Support\CourseAttachmentExternalUrl;
use App\Support\ResumableDownloadResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

final class CoursePdfController extends Controller
{
    public function __construct(
        private CourseModuleAccessService $access,
        private CourseAttachmentService $attachments,
        private CourseRevisionResolver $revisions,
        private ApiResponseService $responses
    ) {}

    /** Get all active PDFs for an actively enrolled user. */
    public function index(int|string $courseId): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return $this->responses->error('سجّل الدخول أولًا', 401);
        }

        $course = Course::find($courseId);
        if (! $course) {
            return $this->responses->error('الكورس غير متاح', 404);
        }
        $course = $this->revisions->canonicalFor($course);
        if (! $this->access->hasCourseAccess($user, $course)) {
            return $this->responses->error('هذا الكورس غير مضاف إلى حسابك', 403);
        }

        $pdfs = $course->activePdfs()->get()->map(function (CoursePdf $pdf) use ($course, $user): array {
            return $this->metadata($pdf, $course, $user);
        });

        return $this->responses->success($pdfs, 'تم تحميل مرفقات الكورس');
    }

    /** Get entitled PDF metadata without exposing a storage key. */
    public function show(Request $request, int|string $courseId, int|string $pdfId): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return $this->responses->error('سجّل الدخول أولًا', 401);
        }
        $course = Course::query()->find($courseId);
        if (! $course) {
            return $this->responses->error('الكورس غير متاح', 404);
        }
        $course = $this->revisions->canonicalFor($course);
        if (! $this->access->hasCourseAccess($user, $course)) {
            return $this->responses->error('هذا الكورس غير مضاف إلى حسابك', 403);
        }

        $pdf = $this->attachments->currentPublishedFile($course, (int) $pdfId);
        if (! $pdf?->is_active) {
            return $this->responses->error('المرفق غير متاح', 404);
        }

        $token = $request->attributes->get('rokn_api_token');
        $sessionId = $request->boolean('transfer') && $token instanceof ApiToken ? $token->session_id : null;

        return $this->responses->success(
            $this->attachments->pdfPayload($user, $course, $pdf, $sessionId),
            'تم تحميل مرفق الكورس'
        )->header('Cache-Control', 'private, no-store');
    }

    /** Deliver a signed course file. Native uploads also require an active session proof. */
    public function download(
        Request $request,
        int|string $course,
        int|string $pdf
    ): Response {
        $user = $this->access->userFromOwnerClaim($request->query('owner'));
        abort_unless($user !== null, 403);

        $courseModel = $this->revisions->canonicalFor(Course::query()->findOrFail($course));
        $pdfModel = $this->attachments->currentPublishedFile($courseModel, (int) $pdf);
        abort_unless($pdfModel !== null, 404);
        abort_unless($this->access->canDownloadPdf($user, $courseModel, $pdfModel), 403);

        $appDownload = $request->boolean('app_download');
        if ($appDownload || $pdfModel->requiresAppDownloadProof()) {
            abort_unless($appDownload && $this->access->hasAppDownloadProof(
                $user,
                $request->query('proof_hash'),
                $request->header('X-Rokn-Download-Proof')
            ), 403);
            // A published revision can replace an upload with an external
            // pointer. Let the app renew metadata before opening that host.
            abort_unless($pdfModel->requiresAppDownloadProof(), 410);
        }

        if ($pdfModel->isExternal()) {
            $url = CourseAttachmentExternalUrl::normalize((string) $pdfModel->external_url);
            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
            ]);
        }

        $expiresAt = Carbon::createFromTimestampUTC((int) $request->query('expires'));
        if ($pdfModel->requiresBrowserDownload()) {
            return redirect()->to($this->access->browserPdfUrl($user, $courseModel, $pdfModel, $expiresAt), 302, [
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
            ]);
        }

        $file = $this->attachments->pdfFile($pdfModel);
        abort_unless($file !== null, 404);

        return ResumableDownloadResponse::make([...$file, 'expires_at' => $expiresAt]);
    }

    /** @return array<string, mixed> */
    private function metadata(CoursePdf $pdf, Course $course, User $user): array
    {
        return $this->attachments->pdfPayload($user, $course, $pdf);
    }
}
