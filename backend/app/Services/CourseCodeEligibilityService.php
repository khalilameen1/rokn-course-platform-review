<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CourseCode;
use App\Models\CourseGrantClaim;
use App\Models\User;
use App\Support\CourseCodeRejection;

/** Read-only admission rules; the writer passes freshly locked user/code/course rows. */
final class CourseCodeEligibilityService
{
    public function __construct(private readonly CourseEntitlementService $access) {}

    /** @return array{already_enrolled: bool, rejection: ?CourseCodeRejection} */
    public function assess(CourseCode $code, User $user, ?int $expectedCourseId, ?Course $course = null): array
    {
        if ($expectedCourseId !== null && $expectedCourseId !== $code->targetCourseId()) {
            $rejection = CourseCodeRejection::COURSE_MISMATCH;
        } elseif ($code->type !== 'course') {
            $rejection = CourseCodeRejection::LEGACY_RETIRED;
        } elseif (! $this->courseAvailable($code, $course ?? $code->course)) {
            $rejection = CourseCodeRejection::COURSE_UNAVAILABLE;
        } elseif ($this->access->hasLearningAccess((int) $user->id, (int) $code->course_id)) {
            return ['already_enrolled' => true, 'rejection' => null];
        } else {
            $rejection = $this->claimRejection($code, $user);
        }

        return ['already_enrolled' => false, 'rejection' => $rejection];
    }

    public function rejectionFor(CourseCode $code, User $user, ?Course $course = null): ?CourseCodeRejection
    {
        return $this->assess($code, $user, null, $course)['rejection'];
    }

    private function claimRejection(CourseCode $code, User $user): ?CourseCodeRejection
    {
        if ($this->hasReachedGrantLimit($code, $user)) {
            return CourseCodeRejection::GRANT_ALREADY_CLAIMED;
        }
        if (! $this->emailEligible($code, $user)) {
            return CourseCodeRejection::EMAIL_NOT_ELIGIBLE;
        }
        $availabilityRejection = match ($code->availabilityStatus()) {
            'active' => null,
            'inactive' => CourseCodeRejection::DISABLED,
            'expired' => CourseCodeRejection::EXPIRED,
            'not_yet_active' => CourseCodeRejection::NOT_STARTED,
            'exhausted' => CourseCodeRejection::EXHAUSTED,
        };
        if ($availabilityRejection !== null) {
            return $availabilityRejection;
        }

        return $code->usages()->where('user_id', $user->id)->exists()
            ? CourseCodeRejection::ALREADY_USED
            : null;
    }

    private function courseAvailable(CourseCode $code, ?Course $course): bool
    {
        return $course !== null
            && (int) $course->id === (int) $code->course_id
            && (bool) $course->is_catalog_visible
            && $course->isPublishedForLearning();
    }

    public function hasReachedGrantLimit(CourseCode $code, User $user): bool
    {
        if (! $code->isInstitutionalGrant()) {
            return false;
        }
        $normalizedEmail = mb_strtolower(trim((string) $user->email));

        // Account deletion/reassignment does not make an acquisition claim new.
        return CourseGrantClaim::query()->where(function ($query) use ($user, $normalizedEmail): void {
            $query->where('user_id', $user->id);
            if ($normalizedEmail !== '') {
                $query->orWhere('normalized_email_hash', CourseGrantClaim::emailHash($normalizedEmail));
            }
        })->exists();
    }

    private function emailEligible(CourseCode $code, User $user): bool
    {
        $domains = collect($code->allowed_email_domains ?? [])
            ->map(fn ($domain) => ltrim(mb_strtolower(trim((string) $domain)), '@'))
            ->filter()->values();
        if ($domains->isEmpty()) {
            return true;
        }
        if (! $user->email_verified_at) {
            return false;
        }
        $email = mb_strtolower((string) $user->email);
        $domain = str_contains($email, '@') ? substr(strrchr($email, '@'), 1) : '';

        return $domain !== '' && in_array($domain, CourseCode::normalizeEmailDomains($domains->all()), true);
    }
}
