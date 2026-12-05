<?php

declare(strict_types=1);

namespace App\Support;

final class CoachMessageLimits
{
    public const MAX_ANSWER_CHARACTERS = 12000;

    public static function courseQuestionLength(): int
    {
        return (int) config('learner_contracts.coach_message_limits.course_question_graphemes');
    }

    public static function attachmentsPerMessage(): int
    {
        return (int) config('learner_contracts.coach_message_limits.attachments_per_message');
    }

    public static function projectReplyLength(): int
    {
        return (int) config('learner_contracts.coach_message_limits.project_reply_code_points');
    }
}
