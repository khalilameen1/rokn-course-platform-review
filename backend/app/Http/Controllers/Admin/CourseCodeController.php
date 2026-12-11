<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\CourseCodeResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CourseCodeIndexRequest;
use App\Models\CourseCode;
use App\Services\AdminCourseCodeReadService;
use App\Support\BusinessClock;
use App\Support\CsvDownload;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CourseCodeResource owns the Filament screens reached through these dashboard routes. */
class CourseCodeController extends Controller
{
    public function __construct(
        private readonly AdminCourseCodeReadService $reader
    ) {}

    public function index(CourseCodeIndexRequest $request): RedirectResponse
    {
        return redirect()->to(CourseCodeResource::listUrl($request->validated()));
    }

    /**
     * Redirect saved create bookmarks to the native editor.
     */
    public function create(): RedirectResponse
    {
        return redirect()->to(CourseCodeResource::getUrl('create'));
    }

    public function show(CourseCode $courseCode): RedirectResponse
    {
        return redirect()->to(CourseCodeResource::getUrl('view', ['record' => $courseCode->id]));
    }

    /**
     * Redirect saved edit bookmarks to the native editor.
     */
    public function edit(CourseCode $courseCode): RedirectResponse
    {
        return redirect()->to(CourseCodeResource::getUrl('edit', ['record' => $courseCode->id]));
    }

    public function export(CourseCodeIndexRequest $request): StreamedResponse
    {
        $filters = $request->validated();
        $filename = 'course_codes_'.BusinessClock::now()->format('Y-m-d_H-i-s').'.csv';

        return response()->streamDownload(function () use ($filters): void {
            CsvDownload::open()->insertAll($this->reader->csvRows($filters));
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Export course codes to PDF for printing
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function exportToPdf(CourseCodeIndexRequest $request)
    {
        try {
            set_time_limit(300);

            $courseCodes = $this->reader->pdfRows($request->validated());

            if ($courseCodes->isEmpty()) {
                return back()->with('error', 'لا توجد أكواد للتصدير');
            }
            if ($courseCodes->count() > AdminCourseCodeReadService::PDF_LIMIT) {
                return back()->with(
                    'error',
                    "نتيجة PDF أكبر من 500 كود\nضيّق البحث أو استخدم تصدير CSV للسجل الكامل"
                );
            }

            $designSettings = $this->reader->designSettings();

            $data = [
                'course_codes' => $courseCodes,
                'platform_name' => $designSettings->name_ar ?? 'منصة تعليمية',
                'export_date' => BusinessClock::now()->format('Y-m-d H:i:s'),
                'total_codes' => $courseCodes->count(),
            ];

            $pdf = Pdf::loadView('admin.course-codes.pdf', $data)
                ->addInfo(['Author' => $data['platform_name'], 'Creator' => $data['platform_name']]);
            $filename = 'Course_Codes_'.BusinessClock::now()->format('Y-m-d_H-i-s').'.pdf';

            return $pdf->download($filename);

        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            report($e);

            return back()->with('error', 'تعذر تصدير الأكواد الآن');
        }
    }
}
