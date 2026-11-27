<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BunnyVideoCleanupCandidate;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Support\AdminEditorVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reviews eligibility only. Remote deletion belongs to the cleanup worker. */
final class AdminBunnyCleanupReviewService
{
    public const VERIFIED_REASONS = [
        'publish_race_or_failure',
        'superseded_video',
        'unpublished_upload',
        'section_create_rollback',
        'section_update_rollback',
        'section_type_changed',
        'section_deleted',
    ];

    public static function reviewVersion(BunnyVideoCleanupCandidate $candidate): string
    {
        return AdminEditorVersion::for($candidate, [
            'video_guid', 'lesson_id', 'reason', 'eligible_after',
            'requires_review', 'reviewed_at', 'remote_deleted_at',
        ]);
    }

    /** Returns false when a course section still references the video. */
    public function approve(int $candidateId, int $reviewerId): bool
    {
        return DB::transaction(function () use ($candidateId, $reviewerId): bool {
            $candidate = BunnyVideoCleanupCandidate::query()->whereKey($candidateId)
                ->lockForUpdate()->firstOrFail();
            abort_if($candidate->remote_deleted_at, 409, 'تم حذف هذا الفيديو بالفعل');

            return $this->approveLockedCandidate($candidate, $reviewerId);
        }, 3);
    }

    /**
     * @param  list<int|string>  $ids  Validated distinct candidate IDs.
     * @param  array<int|string, string>|null  $versions  Candidate versions captured at confirmation.
     * @return array{approved: int, skipped_active: int}
     */
    public function approveBatch(array $ids, int $reviewerId, ?array $versions = null): array
    {
        return DB::transaction(function () use ($ids, $reviewerId, $versions): array {
            $candidates = BunnyVideoCleanupCandidate::query()
                ->whereIn('id', $ids)
                ->whereNull('remote_deleted_at')
                ->whereNull('reviewed_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($versions !== null && ($candidates->count() !== count($ids)
                || $candidates->contains(fn (BunnyVideoCleanupCandidate $candidate): bool => ! hash_equals(
                    self::reviewVersion($candidate), $versions[$candidate->getKey()] ?? ''
                )))) {
                throw ValidationException::withMessages([
                    'cleanup_ids' => "تغيّر أحد الفيديوهات المحددة\nأعد فتح التأكيد",
                ]);
            }

            $result = ['approved' => 0, 'skipped_active' => 0];
            foreach ($candidates as $candidate) {
                $result[$this->approveLockedCandidate($candidate, $reviewerId) ? 'approved' : 'skipped_active']++;
            }

            return $result;
        }, 3);
    }

    /** Called with the candidate locked; approval is not permission to bypass worker reference checks. */
    private function approveLockedCandidate(BunnyVideoCleanupCandidate $candidate, int $reviewerId): bool
    {
        $activeReference = CourseSection::query()
            ->join('lessons', function ($join): void {
                $join->on('lessons.id', '=', 'course_sections.sectionable_id')
                    ->where('course_sections.sectionable_type', '=', Lesson::class);
            })
            ->where('lessons.bunny_video_id', $candidate->video_guid)
            ->exists();
        if ($activeReference) {
            return false;
        }

        $candidate->forceFill([
            'reviewed_at' => now(),
            'reviewed_by' => $reviewerId,
            'requires_review' => false,
            'eligible_after' => $candidate->eligible_after->isFuture() ? $candidate->eligible_after : now(),
            'last_error' => null,
        ])->save();

        return true;
    }
}
