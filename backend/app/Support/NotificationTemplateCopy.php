<?php

declare(strict_types=1);

namespace App\Support;

final class NotificationTemplateCopy
{
    public const MIN_LENGTH = 3;
    public const TITLE_MAX = 80;
    public const BODY_MAX = 240;
    public const ACTION_MAX = 80;
    public const LINK_MAX = 2000;

    /** Fields required for the action the student will see. */
    public static function requiredActions(bool $active, bool $welcome, mixed $link, mixed $action, bool $courseDestination): array
    {
        if (! $active) {
            return [];
        }
        if ($welcome) {
            return [
                'action_label_ar' => 'اكتب نص الزر الظاهر للزائر',
                'secondary_action_label_ar' => 'اكتب نص الزر الظاهر للزائر',
            ];
        }
        if ($courseDestination) {
            return [];
        }

        return array_filter([
            'action_label_ar' => filled($link) ? 'اكتب نص الزر الذي سيفتح الوجهة' : null,
            'link' => filled($action) ? 'اختر وجهة للزر أو احذف نصه' : null,
        ]);
    }
}
