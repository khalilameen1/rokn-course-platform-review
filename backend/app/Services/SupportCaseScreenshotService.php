<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FeedbackAttachment;
use App\Models\FeedbackReport;
use App\Models\SupportCaseMessage;
use Illuminate\Http\UploadedFile;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Laravel\Facades\Image;
use League\Flysystem\UnableToWriteFile;

/** Screenshot identity, sanitization and staged attachment persistence. */
final readonly class SupportCaseScreenshotService
{
    public function __construct(private StoredFileUploadService $uploads) {}

    /** @return array{path:string,mime_type:string,size_bytes:int,width:int,height:int,sha256:string} */
    public function stage(
        FeedbackReport $report,
        UploadedFile $upload
    ): array {
        try {
            // Decoding applies the EXIF orientation when the extension exists.
            $image = Image::decodePath($upload->getRealPath());
        } catch (\Throwable) {
            abort(422, "تعذّرت قراءة الصورة\nاختر صورة أخرى");
        }
        $image->scaleDown(2048, 2048);
        $encoded = $image->encode(new JpegEncoder(quality: 86))->toString();
        abort_if($encoded === '', 422, "تعذّرت قراءة الصورة\nاختر صورة أخرى");
        $sha = hash('sha256', $encoded);
        $directory = ($report->created_at ?: now())->format('Y/m');
        // Receipts own replay; every new admission gets a separate physical file.
        try {
            $path = $this->uploads->storeTrackedBytes(
                $encoded, $directory.'/'.$report->public_id, 'jpg', 'feedback', options: []
            );
        } catch (UnableToWriteFile) {
            abort(503, 'تعذّر حفظ الصورة الآن');
        }

        return [
            'path' => $path,
            'mime_type' => 'image/jpeg',
            'size_bytes' => strlen($encoded),
            'width' => $image->width(),
            'height' => $image->height(),
            'sha256' => $sha,
        ];
    }

    /** @param array{path:string,mime_type:string,size_bytes:int,width:int,height:int,sha256:string} $staged */
    public function attach(
        FeedbackReport $report,
        SupportCaseMessage $message,
        array $staged
    ): FeedbackAttachment {
        return $report->attachments()->firstOrCreate([
            'support_case_message_id' => $message->id,
            'path' => $staged['path'],
        ], [
            'disk' => 'feedback',
            'mime_type' => $staged['mime_type'],
            'size_bytes' => $staged['size_bytes'],
            'width' => $staged['width'],
            'height' => $staged['height'],
            'sha256' => $staged['sha256'],
            'scan_status' => FeedbackAttachment::SCAN_SANITIZED,
        ]);
    }

    public function fingerprint(?UploadedFile $file): ?array
    {
        if (! $file) {
            return null;
        }
        $hash = hash_file('sha256', $file->getRealPath());
        abort_unless($hash && $file->getSize() > 0, 422, "تعذّرت قراءة الصورة\nاختر صورة أخرى");

        return ['sha256' => $hash, 'size' => (int) $file->getSize()];
    }
}
