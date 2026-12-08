<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PortfolioOperationException;
use App\Models\PortfolioDeletedUpload;
use App\Models\PortfolioItem;
use App\Models\PortfolioMedia;
use App\Models\PortfolioVideoUpload;
use App\Models\User;
use App\Support\DownloadFilename;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use RuntimeException;
use Throwable;

final class PortfolioMediaAuthoringService
{
    public const VIDEO_MIMES = PortfolioVideoUploadService::MIMES;

    private const MAX_IMAGE_DECODE_PIXELS = 12_000_000;

    private const MAX_IMAGE_EDGE = 2560;

    private const COVER_EDGE = 768;

    public function __construct(
        private PortfolioVideoUploadService $videoUploads,
        private BunnyService $bunny,
        private BunnyMediaRegistry $mediaRegistry,
        private PortfolioUploadAccessService $uploadAccess
    ) {}

    public function ownedItem(User $user, int $itemId): PortfolioItem
    {
        return $user->portfolioItems()->available()->findOrFail($itemId);
    }

    /** @return array<string,mixed> */
    public function issueVideo(User $user, int $itemId, array $input): array
    {
        $item = $this->ownedItem($user, $itemId);

        try {
            return $this->videoUploads->issue(
                $user,
                $item,
                (string) $input['idempotency_key'],
                (int) $input['size'],
                (string) $input['mime'],
                (string) $input['original_name'],
                (string) $input['sha256']
            );
        } catch (PortfolioOperationException|ValidationException|ModelNotFoundException|HttpResponseException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);
            throw new PortfolioOperationException(PortfolioOperationException::UPLOAD_FAILED);
        }
    }

    /** @return array<string,mixed> */
    public function renewVideo(User $user, int $itemId, string $claim): array
    {
        $this->ownedItem($user, $itemId);

        try {
            return $this->videoUploads->renew($user, $itemId, $claim);
        } catch (PortfolioOperationException|ValidationException|ModelNotFoundException|HttpResponseException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);
            throw new PortfolioOperationException(PortfolioOperationException::UPLOAD_FAILED);
        }
    }

    public function claimVideo(User $user, int $itemId, string $claim, ?string $caption): PortfolioMedia
    {
        $this->ownedItem($user, $itemId);

        return $this->videoUploads->attach($user, $itemId, $claim, $caption);
    }

    /** @return array{media:PortfolioMedia,replayed:bool} */
    public function appendImage(
        User $user,
        int $itemId,
        UploadedFile $file,
        string $clientRequestId,
        ?string $caption
    ): array {
        if (! Str::isUuid($clientRequestId)) {
            throw ValidationException::withMessages(['client_request_id' => ['معرّف الرفع غير صالح']]);
        }

        $item = $this->ownedItem($user, $itemId);
        [$width, $height] = $this->assertImage($file, 'file');
        $fingerprint = $this->fingerprintImage($file);
        $caption = $caption !== null ? trim($caption) : null;

        return Cache::lock(
            'portfolio-media-upload:'.$user->id.':'.strtolower($clientRequestId),
            3900
        )->block(10, function () use (
            $user,
            $item,
            $file,
            $clientRequestId,
            $fingerprint,
            $caption,
            $width,
            $height
        ): array {
            $item = $this->ownedItem($user, (int) $item->id);
            $this->assertUploadNotDeleted((int) $item->id, $clientRequestId);
            $existing = $item->mediaFiles()
                ->where('client_request_id', $clientRequestId)
                ->first();
            if ($existing) {
                $this->assertReplayMatches($existing, $fingerprint, $caption);

                return ['media' => $existing, 'replayed' => true];
            }

            if ($item->mediaFiles()->where('content_sha256', $fingerprint['sha256'])->exists()) {
                throw ValidationException::withMessages(['file' => ['هذا الملف مضاف بالفعل']]);
            }
            $this->uploadAccess->assertAllowed($user);
            $this->assertCapacityAvailable($item, $fingerprint['sha256']);

            [$path, $thumbnail, $width, $height] = $this->uploadPortfolioImage($file, $width, $height);

            try {
                $result = DB::transaction(function () use (
                    $user,
                    $item,
                    $file,
                    $clientRequestId,
                    $fingerprint,
                    $caption,
                    $path,
                    $thumbnail,
                    $width,
                    $height
                ): array {
                    User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                    $lockedItem = PortfolioItem::query()
                        ->whereKey($item->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                    if ((int) $lockedItem->user_id !== (int) $user->id) {
                        throw (new ModelNotFoundException)
                            ->setModel(PortfolioItem::class, [$item->id]);
                    }
                    if ($lockedItem->deletion_started_at !== null) {
                        throw new PortfolioOperationException(PortfolioOperationException::ITEM_UNAVAILABLE);
                    }
                    $this->assertUploadNotDeleted((int) $lockedItem->id, $clientRequestId);

                    $existing = $lockedItem->mediaFiles()
                        ->where('client_request_id', $clientRequestId)
                        ->first();
                    if ($existing) {
                        $this->assertReplayMatches($existing, $fingerprint, $caption);

                        return ['media' => $existing, 'replayed' => true];
                    }

                    if ($lockedItem->mediaFiles()->where('content_sha256', $fingerprint['sha256'])->exists()) {
                        throw ValidationException::withMessages(['file' => ['هذا الملف مضاف بالفعل']]);
                    }
                    $this->assertCapacityAvailable($lockedItem, $fingerprint['sha256']);
                    $media = $lockedItem->mediaFiles()->create([
                        'client_request_id' => $clientRequestId,
                        'file_path' => $path,
                        'thumbnail_path' => $thumbnail,
                        'file_type' => 'image',
                        // Keep the input receipt so retries match older rows
                        // and the original upload, even after transcoding.
                        'content_sha256' => $fingerprint['sha256'],
                        'mime_type' => $fingerprint['mime'],
                        'size_bytes' => $fingerprint['size'],
                        'original_name' => $this->originalName($file->getClientOriginalName()),
                        'sort_order' => ((int) $lockedItem->mediaFiles()->max('sort_order')) + 1,
                        'caption' => $caption,
                        // Natural size lets public pages reserve the box and
                        // show portrait/9:16 designs without cropping.
                        'width' => $width,
                        'height' => $height,
                    ]);
                    $this->mediaRegistry->consumeStorageCleanupCandidate($path);
                    if ($thumbnail !== null) {
                        $this->mediaRegistry->consumeStorageCleanupCandidate($thumbnail);
                    }
                    $lockedItem->forceFill(['is_public' => false])->touch();

                    return ['media' => $media, 'replayed' => false];
                }, 3);
            } catch (Throwable $exception) {
                $this->cleanupImages($path, $thumbnail);
                throw $exception;
            }

            if ($result['replayed']) {
                $this->cleanupImages($path, $thumbnail);
            }

            return $result;
        });
    }

    /** @return array{0:string,1:?string,2:int,3:int} */
    private function uploadPortfolioImage(UploadedFile $file, int $width, int $height): array
    {
        if ($width > intdiv(self::MAX_IMAGE_DECODE_PIXELS, $height)) {
            throw ValidationException::withMessages(['file' => ['الصورة كبيرة جدًا. اختر نسخة أصغر منها.']]);
        }
        $manager = ImageManager::usingDriver(
            config('intervention-image.driver', Driver::class),
            autoOrientation: true,
            decodeAnimation: false,
        );
        try {
            $image = $manager->decodePath($file->getRealPath());
        } catch (DecoderException) {
            throw ValidationException::withMessages(['file' => ['تعذّرت قراءة الصورة. اختر صورة أخرى.']]);
        }
        $image = $image->scaleDown(self::MAX_IMAGE_EDGE, self::MAX_IMAGE_EDGE);
        $width = $image->width();
        $height = $image->height();
        $path = $this->uploadWebp($image, 90);
        try {
            $thumbnail = max($width, $height) > self::COVER_EDGE
                ? $this->uploadWebp($image->scaleDown(self::COVER_EDGE, self::COVER_EDGE), 85)
                : null;
        } catch (Throwable $exception) {
            $this->cleanupImages($path);
            throw $exception;
        }

        return [$path, $thumbnail, $width, $height];
    }

    private function uploadWebp(ImageInterface $image, int $quality): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'rokn-portfolio-');
        if ($temporary === false) {
            throw new PortfolioOperationException(PortfolioOperationException::UPLOAD_FAILED);
        }
        try {
            $image->encode(new WebpEncoder(quality: $quality, strip: true))->save($temporary);
            if (! filesize($temporary)) {
                throw new PortfolioOperationException(PortfolioOperationException::UPLOAD_FAILED);
            }

            $path = $this->bunny->uploadFileToStorage(
                new UploadedFile($temporary, 'portfolio.webp', 'image/webp', test: true),
                'portfolio',
                'portfolio_upload_unpublished'
            );

            if (! $path) {
                throw new PortfolioOperationException(PortfolioOperationException::UPLOAD_FAILED);
            }

            return $path;
        } finally {
            unlink($temporary);
        }
    }

    private function assertUploadNotDeleted(int $itemId, string $clientRequestId): void
    {
        if (PortfolioDeletedUpload::query()
            ->where('portfolio_item_id', $itemId)
            ->where('client_request_id', strtolower($clientRequestId))
            ->exists()) {
            throw new PortfolioOperationException(PortfolioOperationException::MEDIA_DELETED);
        }
    }

    /** @return array{0:int,1:int} natural width and height */
    private function assertImage(UploadedFile $file, string $field): array
    {
        $mimeType = (string) $file->getMimeType();
        if (! in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw ValidationException::withMessages([
                $field => ['The uploaded file does not match its selected media type.'],
            ]);
        }

        $dimensions = @getimagesize($file->getRealPath());
        $width = (int) ($dimensions[0] ?? 0);
        $height = (int) ($dimensions[1] ?? 0);
        if ($dimensions === false
            || $width < 2
            || $height < 2
            || ($height > 0 && $width > intdiv(40000000, $height))) {
            throw ValidationException::withMessages([
                $field => ['The selected image is damaged or has unsafe dimensions.'],
            ]);
        }

        return [$width, $height];
    }

    /** @return array{sha256:string,size:int,mime:string,file_type:string} */
    private function fingerprintImage(UploadedFile $file): array
    {
        $path = (string) $file->getRealPath();
        $sha256 = $path !== '' ? hash_file('sha256', $path) : false;
        $size = (int) $file->getSize();
        if (! $sha256 || $size <= 0) {
            throw ValidationException::withMessages([
                'file' => ['The selected media file is empty or could not be read completely.'],
            ]);
        }

        return [
            'sha256' => $sha256,
            'size' => $size,
            'mime' => strtolower((string) $file->getMimeType()),
            'file_type' => 'image',
        ];
    }

    private function originalName(?string $name): string
    {
        return DownloadFilename::safe($name, 'portfolio-file');
    }

    private function cleanupImages(?string ...$paths): void
    {
        foreach (array_filter($paths) as $path) {
            $this->mediaRegistry->queueStorageCleanup($path, 'portfolio_rollback', 5);
        }
    }

    /** @param array{sha256:string,size:int,mime:string,file_type:string} $fingerprint */
    private function assertReplayMatches(
        PortfolioMedia $media,
        array $fingerprint,
        ?string $caption
    ): void {
        if (
            ! hash_equals((string) $media->content_sha256, $fingerprint['sha256'])
            || (int) $media->size_bytes !== $fingerprint['size']
            || (string) $media->mime_type !== $fingerprint['mime']
            || (string) $media->file_type !== 'image'
            || trim((string) $media->caption) !== trim((string) $caption)
        ) {
            throw new PortfolioOperationException(PortfolioOperationException::IDENTITY_CONFLICT);
        }
    }

    private function assertCapacityAvailable(PortfolioItem $item, string $sha256): void
    {
        $reservedVideos = PortfolioVideoUpload::query()
            ->reservingSpaceFor($item->id)
            ->where('content_sha256', $sha256)
            ->exists();
        if ($reservedVideos) {
            throw ValidationException::withMessages(['file' => ['هذا الملف قيد الرفع بالفعل']]);
        }

        $reservedCount = PortfolioVideoUpload::query()
            ->reservingSpaceFor($item->id)
            ->count();
        if ($item->mediaFiles()->count() + $reservedCount >= $this->videoUploads->mediaCapacity()) {
            throw ValidationException::withMessages(['file' => ['اكتمل عدد ملفات هذا المشروع']]);
        }
    }
}
