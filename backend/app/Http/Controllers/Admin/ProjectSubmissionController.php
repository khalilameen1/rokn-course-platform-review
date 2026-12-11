<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\ProjectSubmissionResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProjectReviewIndexRequest;
use App\Models\AiInputAttachment;
use App\Models\ProjectSubmission;
use App\Services\ProjectAttachmentDownloadService;
use App\Support\DownloadFilename;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProjectSubmissionController extends Controller
{
    public function index(ProjectReviewIndexRequest $request): RedirectResponse
    {
        return redirect()->to(ProjectSubmissionResource::listUrl($request->validated()));
    }

    public function show(ProjectSubmission $projectSubmission): RedirectResponse
    {
        return redirect()->to(ProjectSubmissionResource::getUrl('view', ['record' => $projectSubmission]));
    }

    public function download(
        ProjectSubmission $projectSubmission,
        ProjectAttachmentDownloadService $downloads
    ): StreamedResponse {
        $file = $downloads->submissionForAdmin($projectSubmission);
        abort_if($file === null, 404);
        Log::info('Dashboard reviewer downloaded learner project artifact.', [
            'reviewer_id' => auth()->id(),
            'reviewer_role' => strtolower((string) auth()->user()?->role),
            'submission_id' => $projectSubmission->id,
        ]);

        return $file['disk']->download($file['path'], $file['name'], [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => DownloadFilename::disposition($file['name']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function downloadAttachment(
        ProjectSubmission $projectSubmission,
        AiInputAttachment $attachment,
        ProjectAttachmentDownloadService $downloads
    ): StreamedResponse {
        $file = $downloads->attachmentForAdmin($projectSubmission, $attachment);
        abort_if($file === null, 404);
        Log::info('Dashboard reviewer downloaded learner project artifact.', [
            'reviewer_id' => auth()->id(),
            'reviewer_role' => strtolower((string) auth()->user()?->role),
            'submission_id' => $projectSubmission->id,
            'attachment_id' => $attachment->id,
            'owner_type' => $attachment->owner_type,
        ]);

        return $file['disk']->download($file['path'], $file['name'], [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => DownloadFilename::disposition($file['name']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
