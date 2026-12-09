<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\FeedbackResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SupportCaseIndexRequest;
use App\Models\FeedbackAttachment;
use App\Models\FeedbackReport;
use App\Services\AdminSupportCaseReadService;
use App\Services\SupportCaseAttachmentDeliveryService;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class FeedbackController extends Controller
{
    public function index(SupportCaseIndexRequest $request): RedirectResponse
    {
        return redirect(FeedbackResource::getUrl('index', ['filters' => ['criteria' => $request->validated()]]));
    }

    public function show(FeedbackReport $feedback): RedirectResponse
    {
        return redirect(FeedbackResource::getUrl('view', ['record' => $feedback->id]));
    }

    public function export(SupportCaseIndexRequest $request, AdminSupportCaseReadService $reads): StreamedResponse
    {
        return $reads->export($request->validated());
    }

    public function attachment(
        FeedbackReport $feedback,
        FeedbackAttachment $attachment,
        SupportCaseAttachmentDeliveryService $delivery
    ): Response {
        abort_unless((int) $attachment->feedback_report_id === (int) $feedback->id, 404);
        $bytes = $delivery->bytes($attachment);

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $feedback->public_id.'.jpg'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
