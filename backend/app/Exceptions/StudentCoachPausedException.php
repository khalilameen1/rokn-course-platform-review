<?php

declare(strict_types=1);

namespace App\Exceptions;

final class StudentCoachPausedException extends \RuntimeException
{
    public const CODE = 'student_coach_paused';

    public const MESSAGE = 'الشات متوقف حاليًا على حسابك';
}
