<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiInputAttachment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

final readonly class ProjectUploadSlots
{
    public function __construct(private AiInputAttachmentService $attachments) {}

    private function key(Project $project, string $attempt, int $index): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "rokn.app/project-upload/{$project->id}/{$attempt}/{$index}")->toString();
    }

    public function store(User $user, Project $project, string $attempt, int $index, UploadedFile $file): AiInputAttachment
    {
        return $this->attachments->store($user, $project->section->course, $file,
            AiInputAttachment::PURPOSE_PROJECT_SUBMISSION, $this->key($project, $attempt, $index), (int) $project->id);
    }

    /** @return array<int,AiInputAttachment> keyed by the original file position */
    public function received(User $user, Project $project, string $attempt): array
    {
        $keys = array_map(fn (int $index): string => $this->key($project, $attempt, $index),
            range(0, ProjectSubmissionFilePolicy::maximumFiles($project) - 1));
        $rows = AiInputAttachment::query()->where('user_id', $user->id)
            ->where('course_id', $project->section->course_id)
            ->where('purpose', AiInputAttachment::PURPOSE_PROJECT_SUBMISSION)
            ->where('status', AiInputAttachment::READY)
            ->whereIn('client_upload_id', $keys)->get()->keyBy('client_upload_id');
        $slots = [];
        foreach ($keys as $index => $key) {
            if ($row = $rows->get($key)) {
                $slots[$index] = $row;
            }
        }

        return $slots;
    }

    /** @return list<StagedProjectFile> */
    public function files(User $user, Project $project, string $attempt, array $ids): array
    {
        $received = $this->received($user, $project, $attempt);
        $files = [];
        foreach (array_values($ids) as $index => $id) {
            $row = $received[$index] ?? null;
            if (! $row || $row->public_id !== $id) {
                throw ValidationException::withMessages(['submission_attachment_ids' => ['أعد إرسال ملفات المشروع']]);
            }
            $files[] = StagedProjectFile::open($row);
        }

        return $files;
    }
}
