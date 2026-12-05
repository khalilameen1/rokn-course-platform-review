<?php

declare(strict_types=1);

namespace App\Support;

final class ProjectSubmissionText
{
    public static function minimumGraphemes(): int
    {
        return (int) (config('projects.minimum_text_length') ?? config('learner_contracts.project_submission_text.minimum_graphemes'));
    }

    public static function reportMinimumCodePoints(): int
    {
        return (int) config('learner_contracts.project_submission_text.report_minimum_code_points');
    }

    public static function maximumCodePoints(): int
    {
        return (int) config('learner_contracts.project_submission_text.maximum_code_points');
    }
}
