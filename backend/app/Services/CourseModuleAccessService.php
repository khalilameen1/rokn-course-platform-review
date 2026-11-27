<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\CoursePdf;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class CourseModuleAccessService
{
    public function __construct(
        private CourseEntitlementService $courseAccess
    ) {}

    public function hasCourseAccess(User $user, Course $course): bool
    {
        if (
            ! $user->exists
            || ! (bool) $user->active
            || $user->trashed()
        ) {
            return false;
        }

        return $this->courseAccess->hasLearningAccess(
            (int) $user->id,
            (int) $course->id
        );
    }

    public function canDownloadPdf(User $user, Course $course, CoursePdf $pdf): bool
    {
        return (int) $pdf->course_id === (int) $course->id
            && (bool) $pdf->is_active
            && $this->hasCourseAccess($user, $course);
    }

    /** @return array{download_url:string,expires_in_seconds:int,download_url_expires_at:string,download_url_is_temporary:bool,download_proof_required?:true,download_proof?:string} */
    public function temporaryPdfDownloadContract(User $user, Course $course, CoursePdf $pdf, ?string $sessionId = null): array
    {
        $requiresProof = $pdf->requiresAppDownloadProof();
        $minutes = $requiresProof ? min(10, $this->downloadLifetimeMinutes()) : $this->downloadLifetimeMinutes();
        $expiresAt = now()->addMinutes($minutes);
        $parameters = [
            'course' => $course->getKey(),
            'pdf' => $pdf->getKey(),
            'owner' => $this->ownerClaim($user),
        ];
        $transfer = [];
        if ($requiresProof) {
            $parameters['app_download'] = 1;
            $transfer['download_proof_required'] = true;
            if ($sessionId !== null) {
                $proof = Crypt::encryptString($sessionId.'|'.Str::random(48));
                $parameters['proof_hash'] = hash('sha256', $proof);
                $transfer['download_proof'] = $proof;
            }
        }

        $url = $pdf->requiresBrowserDownload()
            ? $this->browserPdfUrl($user, $course, $pdf, $expiresAt)
            : URL::temporarySignedRoute('api.course-pdfs.download', $expiresAt, $parameters);

        return [
            'download_url' => $url,
            'expires_in_seconds' => $minutes * 60,
            'download_url_expires_at' => $expiresAt->toIso8601String(),
            'download_url_is_temporary' => true,
            ...$transfer,
        ];
    }

    public function browserPdfUrl(User $user, Course $course, CoursePdf $pdf, DateTimeInterface $expiresAt): string
    {
        // The learner cookie is hosted on the web origin, which can differ from the API origin.
        return url(URL::temporarySignedRoute('course-attachment.download', $expiresAt, [
            'course' => $course->getKey(),
            'pdf' => $pdf->getKey(),
            'owner' => $this->ownerClaim($user),
        ], absolute: false));
    }

    public function hasAppDownloadProof(User $owner, mixed $expectedHash, #[\SensitiveParameter] ?string $proof): bool
    {
        if (! is_string($expectedHash) || $proof === null || strlen($proof) > 2048
            || ! hash_equals($expectedHash, hash('sha256', $proof))) {
            return false;
        }
        try {
            [$sessionId] = explode('|', Crypt::decryptString($proof), 2);
        } catch (DecryptException) {
            return false;
        }

        return Str::isUuid($sessionId) && $owner->apiTokens()
            ->where('session_id', $sessionId)
            ->whereHasNotExpired()
            ->exists();
    }

    /** Resolve the opaque owner claim after the controller validates its signature. */
    public function userFromOwnerClaim(mixed $claim): ?User
    {
        if (! is_string($claim) || $claim === '') {
            return null;
        }

        try {
            $userId = filter_var(Crypt::decryptString($claim), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
        } catch (DecryptException) {
            return null;
        }

        return $userId === false ? null : User::query()->find($userId);
    }

    private function ownerClaim(User $user): string
    {
        return Crypt::encryptString((string) $user->getKey());
    }

    public function downloadLifetimeMinutes(): int
    {
        return max(5, min(60, (int) config('course_attachments.signed_url_minutes', 30)));
    }
}
