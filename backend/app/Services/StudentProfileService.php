<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProfileUpdateReceipt;
use App\Models\User;
use App\Support\LearnerDisplayName;
use App\Support\PublicDiskUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Laravel\Facades\Image;
use Throwable;

/**
 * Owns learner-editable profile fields and interests.
 *
 * Writes are idempotent per client request id (the Stripe Idempotency-Key
 * model): a replay with the same fingerprint returns the stored outcome, a
 * different payload under the same key is a 409. `profile_revision` is an
 * optimistic-concurrency token, checked under the user row lock.
 */
final readonly class StudentProfileService
{
    public function __construct(
        private StoredFileDeletionService $files,
        private StoredFileUploadService $uploads,
        private PortfolioShareIdentityService $shareIdentity,
        private PortfolioModerationService $publications
    ) {}

    /**
     * @param  array<string, mixed>  $changes  validated column values to write
     * @return array{user: User, replayed: bool}
     */
    public function update(
        User $user,
        ?string $clientRequestId,
        string $requestFingerprint,
        array $changes,
        ?int $expectedRevision,
        ?UploadedFile $profileImage
    ): array {
        $existingReceipt = $this->receipt($user, $clientRequestId);
        if ($existingReceipt) {
            abort_unless(hash_equals((string) $existingReceipt->request_fingerprint, $requestFingerprint), 409);

            return ['user' => $this->presentable($user->fresh()), 'replayed' => true];
        }

        $newImagePath = null;
        $applied = false;
        $replayed = false;
        try {
            if ($profileImage) {
                // Decode and re-encode the raster. This strips metadata and any
                // polyglot payload instead of trusting the extension alone.
                $newImagePath = $this->storeSafeProfileImage($profileImage);
                $changes['profile_image'] = $newImagePath;
            }

            DB::transaction(function () use (
                $user,
                $expectedRevision,
                $clientRequestId,
                $requestFingerprint,
                $changes,
                &$applied,
                &$replayed
            ): void {
                $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
                $receipt = $this->receipt($locked, $clientRequestId);
                if ($receipt) {
                    abort_unless(hash_equals((string) $receipt->request_fingerprint, $requestFingerprint), 409);
                    $replayed = true;

                    return;
                }
                $currentRevision = (int) $locked->getAttribute('profile_revision');
                if ($expectedRevision !== null && $expectedRevision !== $currentRevision) {
                    throw ValidationException::withMessages([
                        'profile' => ['تغيرت بيانات الحساب على جهاز آخر. أعد تحميلها ثم احفظ من جديد.'],
                    ]);
                }

                if (array_key_exists('name', $changes)) {
                    $name = (string) $changes['name'];
                    unset($changes['name']);
                    $changes += LearnerDisplayName::changes($name, $locked->name);
                }

                $editingProfile = $expectedRevision !== null || array_intersect_key(
                    $changes,
                    array_flip(['name', 'job_title', 'portfolio_headline', 'profile_image'])
                ) !== [];
                $nextRevision = $editingProfile ? $currentRevision + 1 : $currentRevision;
                if (array_key_exists('profile_image', $changes)) {
                    $previous = PublicDiskUrl::pathFrom($locked->getRawOriginal('profile_image'));
                    if ($previous !== null) {
                        $this->files->queueReleasedFiles([['disk' => 'public', 'path' => $previous]], (int) $locked->id);
                    }
                }
                $locked->forceFill($changes + ['profile_revision' => $nextRevision])->save();
                $this->publications->updatePublishedIdentity($locked);
                if ($clientRequestId !== null) {
                    ProfileUpdateReceipt::query()->create([
                        'user_id' => $locked->id,
                        'client_request_id' => $clientRequestId,
                        'request_fingerprint' => $requestFingerprint,
                        'profile_revision' => $nextRevision,
                    ]);
                }
                $applied = true;
            });
        } catch (Throwable $exception) {
            if ($newImagePath) {
                $this->files->deleteOrQueue('public', $newImagePath);
            }
            throw $exception;
        }

        if ($newImagePath && ! $applied) {
            $this->files->deleteOrQueue('public', $newImagePath);
        }

        return ['user' => $this->presentable($user->fresh()), 'replayed' => $replayed];
    }

    private function receipt(User $user, ?string $id): ?ProfileUpdateReceipt
    {
        return $id === null ? null : ProfileUpdateReceipt::query()
            ->where('user_id', $user->id)->where('client_request_id', $id)->first();
    }

    /** @param  array<int, int|string>  $classificationIds */
    public function replaceInterests(User $user, array $classificationIds): User
    {
        return DB::transaction(function () use ($user, $classificationIds): User {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked->interests()->sync($classificationIds);

            return $locked->fresh();
        });
    }

    /**
     * Portfolio URLs are unlisted share capabilities, not discoverable
     * usernames. A legacy/custom alias is rotated before any authenticated
     * profile response exposes it, including replayed updates.
     */
    private function presentable(User $user): User
    {
        $this->shareIdentity->ensure($user);

        return $user->fresh();
    }

    private function storeSafeProfileImage(UploadedFile $file): string
    {
        // Decoding applies the EXIF orientation (intervention-image.options
        // .autoOrientation) and skips it, instead of failing, when the
        // lightweight production image omits the EXIF extension.
        $image = Image::decodePath($file->getRealPath())->scaleDown(1024, 1024);
        // The JPEG encoder flattens transparency onto the configured white
        // background, so an uploaded PNG never keeps a black alpha fill.
        $canvas = $image->encode(new JpegEncoder(quality: 86))->toString();

        return $this->uploads->storeTrackedBytes($canvas, 'profiles', 'jpg', options: []);
    }
}
