<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Exceptions\CourseRevisionChangedException;
use App\Exceptions\LessonVideoProcessing;
use App\Http\Controllers\Controller;
use App\Models\Lesson;
use App\Services\ApiResponseService;
use App\Services\PlaybackCapabilityService;
use App\Services\PlaybackManifestService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class PlaybackController extends Controller
{
    public function manifest(
        Request $request,
        Lesson $lesson,
        PlaybackManifestService $manifests,
        ApiResponseService $responses
    ): JsonResponse {
        $request->validate([
            'client' => 'nullable|string|max:24',
            'capability_version' => 'nullable|integer|min:1|max:10',
            'playback_session_id' => 'nullable|uuid',
        ] + PlaybackCapabilityService::validationRules());

        try {
            return $responses->success(
                $manifests->issue(auth('api')->user(), $lesson, $request->only([
                    'client',
                    'capability_version',
                    'playback_session_id',
                    'client_capabilities',
                ])),
                'الفيديو جاهز للتشغيل'
            )->header('Cache-Control', 'private, no-store');
        } catch (CourseRevisionChangedException $exception) {
            return $responses->error(
                "تم تحديث الكورس\nنعيد تحميل أحدث نسخة",
                409,
                $exception->contract(),
                ['code' => 'course_revision_changed']
            );
        } catch (AuthorizationException $exception) {
            $reason = strtolower(trim($exception->getMessage()));
            $projectLocked = in_array($reason, [
                'module_project_not_passed',
                'project_submission_required',
            ], true);
            $purchaseLocked = $reason === 'course_purchase_required';

            return $responses->error(
                $purchaseLocked
                    ? 'أضف الكورس إلى حسابك لتشغيل هذا المقطع'
                    : ($projectLocked
                        ? 'سلّم مشروع العبور لفتح هذا المقطع'
                        : 'هذا المقطع غير متاح الآن'),
                403,
                null,
                ['code' => $purchaseLocked
                    ? 'course_purchase_required'
                    : ($projectLocked
                        ? 'module_project_not_passed'
                        : 'lesson_unavailable')]
            );
        } catch (LessonVideoProcessing) {
            return $responses->error("الفيديو قيد التجهيز\nحاول بعد قليل", 409, null, ['code' => 'video_processing']);
        } catch (RuntimeException $exception) {
            report($exception);

            return $responses->error("تعذر تشغيل الفيديو الآن\nحاول مرة أخرى", 409, null, ['code' => 'video_unavailable']);
        }
    }
}
