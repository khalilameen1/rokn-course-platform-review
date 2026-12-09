<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Lesson;
use App\Services\MediaReconciliationService;
use Illuminate\Http\RedirectResponse;

class MediaHealthController extends Controller
{
    public function probe(
        Lesson $lesson,
        MediaReconciliationService $reconciliation
    ): RedirectResponse {
        $probe = $reconciliation->probeForOperator($lesson);

        return back()->with($probe['healthy'] ? 'success' : 'warning', $probe['message']);
    }

    public function probeCourse(
        Course $course,
        MediaReconciliationService $reconciliation
    ): RedirectResponse {
        $result = $reconciliation->reconcileCourse($course, true, true);
        $unavailable = (int) ($result['counts']['quarantined'] ?? 0);
        $attention = (int) ($result['counts']['attention'] ?? 0);

        if ($result['lessons'] === 0) {
            return back()->with('warning', 'لا توجد مقاطع لفحصها');
        }
        if ($unavailable > 0) {
            return back()->with('warning', "تعذر تشغيل {$unavailable} من فيديوهات الكورس");
        }
        if ($attention > 0) {
            return back()->with('warning', 'توجد مقاطع تحتاج إلى مراجعة');
        }

        return back()->with('success', 'تم تشغيل وفحص فيديوهات الكورس');
    }
}
