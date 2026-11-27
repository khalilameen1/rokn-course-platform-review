<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\User;
use App\Services\CourseAttachmentService;
use App\Services\CourseModuleAccessService;
use App\Services\CourseRevisionResolver;
use App\Services\SocialAuthProviderRegistry;
use App\Support\ResumableDownloadResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

final class CourseAttachmentDownloadController extends Controller
{
    public function __construct(
        private readonly CourseModuleAccessService $access,
        private readonly CourseAttachmentService $attachments,
        private readonly CourseRevisionResolver $revisions,
        private readonly SocialAuthProviderRegistry $providers
    ) {}

    public function __invoke(Request $request, int $course, int $pdf): Response
    {
        $owner = $this->access->userFromOwnerClaim($request->query('owner'));
        abort_unless($owner !== null, 403);

        $student = $request->user('student');
        if (! $student instanceof User || ! $student->is($owner)) {
            // Save only the current first-party URL after signature validation.
            $request->session()->put('student.attachment_intent', $request->fullUrl());

            return response()->view('course-attachment.sign-in', [
                'student' => null,
                'differentAccount' => $student instanceof User,
                'providers' => $this->providers->browserAvailable()->mapWithKeys(
                    fn (string $provider): array => [$provider => $this->providers->labels()[$provider]]
                ),
            ]);
        }

        $courseModel = $this->revisions->canonicalFor(Course::query()->findOrFail($course));
        $attachment = $this->attachments->currentPublishedFile($courseModel, $pdf);
        abort_unless($attachment !== null, 404);
        abort_unless($this->access->canDownloadPdf($student, $courseModel, $attachment), 403);
        abort_unless($attachment->requiresBrowserDownload(), 410);

        $file = $this->attachments->pdfFile(
            $attachment,
            Carbon::createFromTimestampUTC((int) $request->query('expires'))
        );
        abort_unless($file !== null, 404);

        return ResumableDownloadResponse::make($file);
    }
}
