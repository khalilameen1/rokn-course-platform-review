<?php

declare(strict_types=1);

namespace App\Support;

final class CoachMessageLimits
{
    public static function attachmentsPerMessage(): int
    {
        return (int) config('learner_contracts.coach_message_limits.attachments_per_message');
    }

    public static function projectReplyLength(): int
    {
        return (int) config('learner_contracts.coach_message_limits.project_reply_code_points');
    }
}
