<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CertificatePreviewRequest;
use App\Models\Certificate;
use App\Models\Course;
use App\Services\CertificateArtworkRenderer;
use App\Services\CertificateIssuanceSnapshotService;
use App\Services\CourseRevisionResolver;
use Illuminate\Http\Response;

final class CourseCertificatePreviewController extends Controller
{
    public function __invoke(
        CertificatePreviewRequest $request,
        Course $course,
        CourseRevisionResolver $revisions,
        CertificateIssuanceSnapshotService $snapshots,
        CertificateArtworkRenderer $renderer
    ): Response {
        // A GET can read an existing draft, never create one or issue a credential.
        $previewCourse = $revisions->authoringCourseFor($course);
        $snapshot = $snapshots->forPreview($previewCourse);
        $courseName = $snapshots->courseName($previewCourse);
        $hasPassageProjects = $snapshot['certificate_completion_text'] !== '';

        if (! $request->boolean('image')) {
            return response()->view('admin.courses.certificate-preview', [
                'previewCourse' => $previewCourse,
                'courseName' => $courseName,
                'hasPassageProjects' => $hasPassageProjects,
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        $certificate = new Certificate;
        $certificate->forceFill([
            'public_id' => '00000000-0000-0000-0000-000000000000',
            'course_id' => $previewCourse->id,
            'holder_name' => 'اسم المتعلم',
            'course_name' => $courseName !== '' ? $courseName : 'اسم الكورس',
            'certificate_text_template_key' => $previewCourse->certificate_text_template_key,
            'certificate_design_version' => $snapshot['certificate_design_version'],
            'certificate_text' => $snapshot['certificate_text'],
            'certificate_completion_text' => $snapshot['certificate_completion_text'],
            'generated_at' => now(),
        ]);
        $hasProjects = $snapshot['has_projects'];
        $png = $renderer->render($certificate, [
            // A sample must not link to a real learner or a valid credential.
            'url' => $hasProjects ? 'https://preview.invalid/portfolio' : 'https://preview.invalid/certificate',
            'type' => $hasProjects ? 'portfolio' : 'certificate',
            'title' => $hasProjects ? 'أعمال الطالب' : 'التحقق من الشهادة',
            'hint' => 'معاينة فقط',
        ]);

        return response($png)->withHeaders([
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="rokn-certificate-preview.png"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }
}
