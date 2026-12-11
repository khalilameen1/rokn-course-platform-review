<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Course;

final class CourseCatalogueStatus
{
    public static function label(Course $course, bool $hasDraft): string
    {
        if ($course->trashed()) {
            return 'مؤرشف · محتواه غير متاح للطلاب';
        }
        if (! $course->is_coming_soon) {
            $status = $course->is_catalog_visible
                ? ($hasDraft ? 'نسخة منشورة' : 'منشور')
                : 'منشور للطلاب · مخفي من الاكتشاف';
        } else {
            $status = $course->is_catalog_visible ? 'مُعلن في التطبيق · قريبًا' : 'مسودة';
        }

        return $hasDraft ? $status.' · تعديلات محفوظة كمسودة' : $status;
    }
}
