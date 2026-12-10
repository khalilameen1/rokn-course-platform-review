<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Course;
use App\Services\CourseAttachmentService;
use App\Services\CourseModuleAccessService;
use App\Services\CourseRevisionResolver;
use App\Support\ResumableDownloadResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

final class CourseAttachmentDownloadController extends Controller
{
    public function __construct(
        private readonly CourseModuleAccessService $access,
        private readonly CourseAttachmentService $attachments,
        private readonly CourseRevisionResolver $revisions
    ) {}

    public function __invoke(Request $request, int $course, int $pdf): Response
    {
        $owner = $this->access->userFromOwnerClaim($request->query('owner'));
        abort_unless($owner !== null, 403);

        $courseModel = $this->revisions->canonicalFor(Course::query()->findOrFail($course));
        $attachment = $this->attachments->currentPublishedFile($courseModel, $pdf);
        abort_unless($attachment !== null, 404);
        abort_unless($this->access->canDownloadPdf($owner, $courseModel, $attachment), 403);
        abort_unless($attachment->requiresBrowserDownload(), 410);

        $file = $this->attachments->pdfFile($attachment);
        abort_unless($file !== null, 404);

        return ResumableDownloadResponse::make([
            ...$file,
            'expires_at' => Carbon::createFromTimestampUTC((int) $request->query('expires')),
        ]);
    }
}
