<?php

namespace App\Events;

use App\Models\Course;
use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;

class CourseCompleted
{
    use Dispatchable, InteractsWithSockets;

    public readonly int $userId;

    public readonly int $courseId;

    public function __construct(
        User|int $user,
        Course|int $course,
        public readonly ?int $curriculumRevision = null,
        public readonly ?array $rewardContract = null
    ) {
        $this->userId = $user instanceof User ? (int) $user->getKey() : $user;
        $this->courseId = $course instanceof Course ? (int) $course->getKey() : $course;
    }

}
