<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\AttachmentUploadRejected;
use App\Models\AiInputAttachment;
use App\Models\Course;
use App\Models\CourseChatTurn;
use App\Models\ProjectFeedbackMessage;
use App\Models\ProjectSubmission;
use App\Models\User;
use App\Support\DownloadFilename;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;

final class AiInputAttachmentService
{
    public function __construct(
        private readonly StoredFileDeletionService $storedFiles,
        private readonly StoredFileUploadService $uploads,
        private readonly AiAttachmentContent $content
    ) {}

    /** @return list<string> */
    public function allowedMimeTypes(): array
    {
        return $this->content->allowedMimeTypes();
    }

    /** @param list<string>|null $allowed @return list<string> */
    public function requestMimeTypes(?array $allowed = null): array
    {
        return $this->content->requestMimeTypes($allowed);
    }

    /** Fileinfo reports valid OOXML packages as application/zip on some hosts. */
    public function canonicalMime(UploadedFile $file): ?string
    {
        return $this->content->canonicalMime($file);
    }

    public function canonicalExtension(string $mime): string
    {
        return $this->content->canonicalExtension($mime);
    }

    public function store(
        User $user,
        Course $course,
        UploadedFile $file,
        string $purpose,
        string $clientUploadId,
        ?int $projectId = null
    ): AiInputAttachment {
        $mime = $this->canonicalMime($file);
        if ($mime === null) {
            throw AttachmentUploadRejected::unsupported();
        }
        $sha = hash_file('sha256', $file->getRealPath());
        if (! is_string($sha)) {
            throw new \RuntimeException('Unable to fingerprint AI attachment.');
        }
        $size = (int) $file->getSize();
        $safeName = DownloadFilename::safe(
            $file->getClientOriginalName(),
            'rokn-input',
            $this->canonicalExtension($mime)
        );
        $existing = AiInputAttachment::query()
            ->where('user_id', $user->id)
            ->where('client_upload_id', $clientUploadId)
            ->first();
        if ($existing) {
            $this->assertReplay($existing, $course, $purpose, $sha, $size);

            return $existing;
        }
        $disk = (string) config('projects.submission_disk', 'local');
        $directory = $projectId === null ? "ai_inputs/{$user->id}/{$course->id}" : "project_submissions/{$user->id}/{$projectId}";
        // Accepted uploads replay their reservation above. A new physical
        // attempt must not share a path with a failed attempt's cleanup.
        $operationIdentity = implode('|', [
            'ai-input', $user->id, $course->id, $purpose, strtolower($clientUploadId), $sha, Str::uuid(),
        ]);
        $path = $this->uploads->trackedUploadDestination(
            $file,
            $directory,
            $disk,
            $operationIdentity
        );
        $reservation = DB::transaction(function () use (
            $user, $course, $clientUploadId, $purpose, $disk, $path, $safeName, $mime, $sha, $size
        ): AiInputAttachment {
            User::query()->whereKey($user->id)->where('active', true)
                ->lockForUpdate()->firstOrFail();
            $existing = AiInputAttachment::query()
                ->where('user_id', $user->id)
                ->where('client_upload_id', $clientUploadId)
                ->lockForUpdate()->first();
            if ($existing) {
                $this->assertReplay($existing, $course, $purpose, $sha, $size);

                return $existing;
            }
            // The current contract applies to new reservations. A matching
            // receipt keeps the original file identity across contract changes.
            if (! $this->content->allowsMimeType($mime)) {
                throw AttachmentUploadRejected::unsupported();
            }

            $staged = AiInputAttachment::query()
                ->where('user_id', $user->id)
                ->whereNull('owner_id')
                ->whereIn('status', [AiInputAttachment::ALLOCATING, AiInputAttachment::READY]);
            $maxFiles = max(1, (int) config('openrouter.attachment_staging_max_files_per_user', 12));
            $maxBytes = max(1, (int) config('openrouter.attachment_staging_max_bytes_per_user', 67108864));
            if ((clone $staged)->count() >= $maxFiles
                || (int) (clone $staged)->sum('size_bytes') + $size > $maxBytes) {
                throw AttachmentUploadRejected::stagingLimit();
            }

            return AiInputAttachment::query()->create([
                'public_id' => (string) Str::uuid(), 'user_id' => $user->id,
                'course_id' => $course->id, 'client_upload_id' => $clientUploadId,
                'purpose' => $purpose, 'storage_disk' => $disk, 'storage_path' => $path,
                'original_file_name' => $safeName,
                'mime_type' => $mime, 'size_bytes' => $size,
                'sha256' => $sha, 'status' => AiInputAttachment::ALLOCATING,
            ]);
        }, 3);

        // A completed idempotent replay does not rewrite provider storage.
        if ($reservation->status === AiInputAttachment::READY) {
            return $reservation;
        }

        try {
            // The quota reservation is cheap and precedes the cleanup ledger,
            // so rejected uploads cannot flood either storage or the ledger.
            // The ledger still commits before the first byte is written.
            $this->uploads->writeTrackedUpload($file, $path, $disk);
            $updated = AiInputAttachment::query()
                ->whereKey($reservation->id)
                ->where('status', AiInputAttachment::ALLOCATING)
                ->update(['status' => AiInputAttachment::READY, 'updated_at' => now()]);
            if ($updated !== 1) {
                throw new \RuntimeException('AI attachment reservation was lost.');
            }

            return $reservation->fresh();
        } catch (Throwable $exception) {
            AiInputAttachment::query()
                ->whereKey($reservation->id)
                ->where('status', AiInputAttachment::ALLOCATING)
                ->delete();
            $this->storedFiles->deleteOrQueue($disk, $path);
            throw $exception;
        }
    }

    /** Register a project file already stored once by ProjectSubmissionService. */
    public function registerStored(
        User $user,
        Course $course,
        string $path,
        string $disk,
        string $name,
        string $mime,
        int $size,
        string $sha,
        string $clientUploadId,
        int $submissionId
    ): AiInputAttachment {
        return AiInputAttachment::query()->createOrFirst(
            ['user_id' => $user->id, 'client_upload_id' => $clientUploadId],
            [
                'public_id' => (string) Str::uuid(),
                'course_id' => $course->id,
                'purpose' => AiInputAttachment::PURPOSE_PROJECT_SUBMISSION,
                'owner_type' => AiInputAttachment::OWNER_PROJECT_SUBMISSION,
                'owner_id' => $submissionId,
                'storage_disk' => $disk,
                'storage_path' => $path,
                'original_file_name' => $name,
                'mime_type' => strtolower($mime),
                'size_bytes' => $size,
                'sha256' => $sha,
                'status' => AiInputAttachment::READY,
            ]
        );
    }

    /** @param list<string> $publicIds */
    public function claim(
        User $user,
        Course $course,
        array $publicIds,
        string $purpose,
        string $ownerType,
        int $ownerId
    ): Collection {
        $publicIds = array_values(array_unique(array_filter($publicIds)));
        if ($publicIds === []) {
            return collect();
        }

        return DB::transaction(function () use (
            $user, $course, $publicIds, $purpose, $ownerType, $ownerId
        ): Collection {
            if (! User::query()->whereKey($user->id)->where('active', true)
                ->lockForUpdate()->exists()) {
                throw new UnexpectedValueException('AI attachment owner is unavailable.');
            }
            $attachments = AiInputAttachment::query()
                ->whereIn('public_id', $publicIds)
                ->lockForUpdate()
                ->get();
            if ($attachments->count() !== count($publicIds)) {
                throw new UnexpectedValueException('AI attachment identity mismatch.');
            }
            $claimed = collect();
            foreach ($attachments as $attachment) {
                if (
                    (int) $attachment->user_id !== (int) $user->id
                    || (int) $attachment->course_id !== (int) $course->id
                    || $attachment->purpose !== $purpose
                    || $attachment->status !== AiInputAttachment::READY
                ) {
                    throw new UnexpectedValueException('AI attachment ownership conflict.');
                }
                if ($attachment->owner_id && (
                    $attachment->owner_type !== $ownerType
                    || (int) $attachment->owner_id !== $ownerId
                )) {
                    if (! $this->ownerIsTerminal($attachment)) {
                        throw new UnexpectedValueException('AI attachment ownership conflict.');
                    }
                    $attachment = AiInputAttachment::query()->create([
                        ...$attachment->only([
                            'user_id', 'course_id', 'purpose', 'storage_disk', 'storage_path',
                            'original_file_name', 'mime_type', 'size_bytes', 'sha256', 'status',
                            'provider_annotations', 'processed_at',
                        ]),
                        'public_id' => (string) Str::uuid(),
                        'client_upload_id' => (string) Str::uuid(),
                        'owner_type' => $ownerType,
                        'owner_id' => $ownerId,
                    ]);
                    $claimed->push($attachment);

                    continue;
                }
                $attachment->forceFill([
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                ])->save();
                $claimed->push($attachment);
            }

            return $claimed;
        }, 3);
    }

    private function ownerIsTerminal(AiInputAttachment $attachment): bool
    {
        if ($attachment->owner_type === AiInputAttachment::OWNER_COURSE_CHAT_TURN) {
            return CourseChatTurn::query()->whereKey($attachment->owner_id)
                ->whereIn('status', [CourseChatTurn::FAILED, CourseChatTurn::CANCELLED])
                ->exists();
        }
        if ($attachment->owner_type === AiInputAttachment::OWNER_PROJECT_FEEDBACK_MESSAGE) {
            return ProjectFeedbackMessage::query()->whereKey($attachment->owner_id)
                ->whereIn('status', [ProjectFeedbackMessage::FAILED, ProjectFeedbackMessage::CANCELLED])
                ->exists();
        }

        return false;
    }

    public function forOwner(string $ownerType, int $ownerId): Collection
    {
        return AiInputAttachment::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('status', AiInputAttachment::READY)
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, AiInputAttachment> */
    public function forProjectSubmission(ProjectSubmission $submission): Collection
    {
        $ready = $submission->aiInputAttachments()
            ->where('user_id', $submission->user_id)
            ->where('purpose', AiInputAttachment::PURPOSE_PROJECT_SUBMISSION)
            ->where('status', AiInputAttachment::READY)
            ->orderBy('id')
            ->get();
        $files = data_get($submission->submission_metadata, 'files');
        if ($files === null || $files === []) {
            // Earlier submissions only recorded the primary object on the row.
            if ($submission->submission_file && ! $ready->contains('storage_path', $submission->submission_file)) {
                throw new UnexpectedValueException('The primary project attachment is not available for review.');
            }

            return $ready;
        }
        if (! is_array($files) || count($files) !== $ready->count()) {
            throw new UnexpectedValueException('The project attachment list is incomplete.');
        }

        $byPath = $ready->keyBy('storage_path');
        $ordered = collect();
        foreach ($files as $file) {
            $attachment = $byPath->pull((string) ($file['path'] ?? ''));
            if (
                ! $attachment
                || (isset($file['storage_disk']) && $file['storage_disk'] !== $attachment->storage_disk)
                || (isset($file['sha256']) && $file['sha256'] !== $attachment->sha256)
                || (isset($file['mime_type']) && $file['mime_type'] !== $attachment->mime_type)
                || (isset($file['size_bytes']) && (int) $file['size_bytes'] !== (int) $attachment->size_bytes)
            ) {
                throw new UnexpectedValueException('A registered attachment does not match the submitted project.');
            }
            $ordered->push($attachment);
        }

        return $ordered;
    }

    /** @return list<array<string,mixed>> */
    public function providerParts(Collection $attachments, bool $preserveFullText = false): array
    {
        return $this->content->providerParts($attachments, $preserveFullText);
    }

    /** Validate/count local submission text before admission using the review extraction contract. */
    public function reviewInputCharacterCount(UploadedFile $file): int
    {
        return $this->content->reviewInputCharacterCount($file);
    }

    public function markProcessed(Collection $attachments, array $annotations): void
    {
        foreach ($attachments as $attachment) {
            $matched = array_values(array_filter($annotations, static function ($annotation) use ($attachment): bool {
                if (! is_array($annotation)) {
                    return false;
                }
                $hash = strtolower(trim((string) data_get($annotation, 'file.hash', '')));
                $name = trim((string) data_get($annotation, 'file.name', data_get($annotation, 'file.filename', '')));

                return ($hash !== '' && hash_equals(strtolower((string) $attachment->sha256), $hash))
                    || ($name !== '' && $name === (string) $attachment->original_file_name);
            }));
            if ($matched === [] && $attachments->count() === 1) {
                $matched = $annotations;
            }
            $attachment->forceFill([
                'provider_annotations' => $matched === [] ? null : $matched,
                'processed_at' => now(),
                'failure_code' => null,
            ])->save();
        }
    }

    public function providerAnnotations(Collection $attachments): array
    {
        return $attachments->flatMap(static fn (AiInputAttachment $attachment): array => is_array($attachment->provider_annotations) ? $attachment->provider_annotations : []
        )->unique(static fn ($annotation): string => hash('sha256', json_encode($annotation) ?: ''))
            ->values()->all();
    }

    public function estimatedInputTokens(Collection $attachments): int
    {
        return $this->content->estimatedInputTokens($attachments);
    }

    public function estimatedUploadedFileTokens(UploadedFile $file): int
    {
        return $this->content->estimatedUploadedFileTokens($file);
    }

    private function assertReplay(
        AiInputAttachment $attachment,
        Course $course,
        string $purpose,
        string $sha,
        int $size
    ): void {
        if (
            (int) $attachment->course_id !== (int) $course->id
            || $attachment->purpose !== $purpose
            || ! hash_equals((string) $attachment->sha256, $sha)
            || (int) $attachment->size_bytes !== $size
        ) {
            throw AttachmentUploadRejected::identityConflict();
        }
        if ($purpose === AiInputAttachment::PURPOSE_PROJECT_SUBMISSION && $attachment->status === AiInputAttachment::ALLOCATING) {
            throw AttachmentUploadRejected::allocationPending();
        }
        if ($attachment->status !== AiInputAttachment::READY) {
            throw AttachmentUploadRejected::identityConflict();
        }
    }
}
