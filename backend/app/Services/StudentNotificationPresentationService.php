<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\StudentNotification;
use App\Support\NotificationImage;
use App\Support\RoknAppLink;
use App\Support\UnicodeText;

final class StudentNotificationPresentationService
{
    /** Home uses the live course, not the campaign's historical copy/artwork.
     * @return array{id:int,title:string,image_url:string}|null
     */
    public function homeCourse(Course $course): ?array
    {
        $title = UnicodeText::clean($course->title);
        $image = NotificationImage::url($course->image);
        if ($title === '' || $image === null) {
            return null;
        }

        return ['id' => (int) $course->id, 'title' => mb_substr($title, 0, 240), 'image_url' => $image];
    }

    public function learnerText(mixed $value, string $fallback): string
    {
        // These fields contain authored copy and course names. Delivery errors
        // belong to failure_code, not a blacklist of words inside that copy.
        $text = UnicodeText::clean($value);

        return $text === '' ? $fallback : mb_substr($text, 0, 240);
    }

    /** @return array{notification_type:string,course_id:?int,image_url:?string,action_label_ar:string,action_label_en:string,link:?string} */
    public function for(StudentNotification $notification): array
    {
        $course = $this->courseFor($notification);
        $courseBound = in_array($notification->notifiable_type, [Course::class, Lesson::class], true);
        $courseUnavailable = $courseBound
            && (
                ! $course
                || ! $course->isPublishedForLearning()
            );
        if ($courseUnavailable) {
            $course = null;
        }
        $courseId = $course ? (int) $course->id : null;
        $type = (string) $notification->notification_type;
        [$fallbackActionAr, $fallbackActionEn] = $courseUnavailable
            ? ['افتح ركن', 'Open Rokn']
            : $this->actions($type);
        $actionAr = $courseUnavailable
            ? $fallbackActionAr
            : (trim((string) $notification->action_label_ar) ?: $fallbackActionAr);
        $actionEn = $courseUnavailable
            ? $fallbackActionEn
            : (trim((string) $notification->action_label_en) ?: $fallbackActionEn);
        $explicitImage = NotificationImage::url($notification->image_url);
        $link = $this->safeLink($courseUnavailable ? null : $notification->link, $type, $courseId);
        if ($courseUnavailable && $link === null) {
            $link = 'rokn://home';
        }

        return [
            'notification_type' => $type,
            'course_id' => $courseId,
            'image_url' => $explicitImage ?: NotificationImage::url($course?->image),
            'action_label_ar' => $link === null ? '' : $actionAr,
            'action_label_en' => $link === null ? '' : $actionEn,
            'link' => $link,
        ];
    }

    private function courseFor(StudentNotification $notification): ?Course
    {
        if ($notification->relationLoaded('notifiable')) {
            $notifiable = $notification->notifiable;
            if ($notifiable instanceof Course) {
                return $notifiable;
            }
            if ($notifiable instanceof Lesson) {
                return $notifiable->relationLoaded('course')
                    ? $notifiable->course
                    : $notifiable->course()->first();
            }

            // Eager loading already proved that the referenced model is gone
            // (or is not course-bound). Do not issue the same lookup again for
            // every historical inbox row.
            return null;
        }
        if ($notification->notifiable_type === Course::class && $notification->notifiable_id) {
            return Course::query()->find((int) $notification->notifiable_id);
        }
        if ($notification->notifiable_type === Lesson::class && $notification->notifiable_id) {
            return Lesson::query()
                ->with('course')
                ->find((int) $notification->notifiable_id)?->course;
        }

        return null;
    }

    /** @return array{string,string} */
    private function actions(string $type): array
    {
        return match ($type) {
            'coins_claimed', 'package_purchased', 'coin_reward', 'whatsapp_connected' => ['افتح المحفظة', 'View balance'],
            'coin_offer' => ['افتح العرض', 'View offer'],
            'learning_nudge', 'continue_course', 'course_enrolled', 'institutional_grant' => ['أكمل من مكانك', 'Continue learning'],
            'course_promotion' => ['تفاصيل الكورس', 'View course'],
            'new_course' => ['افتح الكورس', 'View new course'],
            'new_course_lesson' => ['شاهد الآن', 'Watch now'],
            'course_update' => ['افتح الكورس', 'View course'],
            'project_update' => ['افتح النتيجة', 'View result'],
            'certificate_ready', 'course_completed' => ['افتح الشهادة', 'View certificate'],
            'support_case_update' => ['افتح البلاغ', 'View case'],
            default => ['افتح ركن', 'Open Rokn'],
        };
    }

    private function safeLink(?string $link, string $type, ?int $courseId): ?string
    {
        $fallback = match (true) {
            in_array($type, ['certificate_ready', 'course_completed'], true) => 'rokn://profile/certificates',
            $type === 'project_update' => 'rokn://profile',
            default => null,
        };

        if (in_array($type, ['coins_claimed', 'package_purchased', 'coin_reward', 'coin_offer', 'whatsapp_connected'], true)) {
            return 'rokn://wallet';
        }
        if ($courseId !== null && $courseId > 0) {
            $courseDestination = self::courseDestination($type);
            if ($courseDestination !== null) {
                return RoknAppLink::course($courseId, $courseDestination === 'watch') ?? $fallback;
            }
        }

        $link = trim((string) $link);
        if ($link === '') {
            return $fallback;
        }

        return RoknAppLink::normalize($link) ?? $fallback ?? 'rokn://home';
    }

    public static function hasCourseDestination(string $type): bool
    {
        return self::courseDestination($type) !== null;
    }

    private static function courseDestination(string $type): ?string
    {
        return match ($type) {
            'learning_nudge', 'continue_course', 'course_enrolled', 'institutional_grant' => 'watch',
            'course_promotion', 'new_course', 'new_course_lesson', 'course_update' => 'details',
            default => null,
        };
    }
}
