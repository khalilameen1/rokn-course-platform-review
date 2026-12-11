<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use App\Support\DownloadFilename;
use App\Support\UnicodeText;
use FPDF;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Laravel\Facades\Image;

final class CertificatePdfService
{
    /**
     * Wrap the immutable issued image in a page with the exact same aspect
     * ratio. The PDF is a delivery format, not a second certificate renderer,
     * so its pixels can never disagree with the artifact verified by the QR.
     */
    public function download(Certificate $certificate): Response
    {
        if (
            ! $certificate->isActiveCredential()
            || ! $certificate->hasCompleteCredentialSnapshot()
            || ! $certificate->hasStoredArtifact()
        ) {
            throw new \RuntimeException('Certificate is not available for download.');
        }
        $disk = Storage::disk((string) config('certificate.disk', 'public'));
        $path = trim((string) $certificate->image_path);
        $bytes = $path !== '' ? $disk->get($path) : '';
        if ($bytes === '') {
            throw new \RuntimeException('Certificate artifact is empty.');
        }

        $image = @getimagesizefromstring($bytes);
        if (! is_array($image) || (int) $image[0] < 1 || (int) $image[1] < 1) {
            throw new \RuntimeException('Certificate artifact is not a supported image.');
        }

        $type = match ($image[2]) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpeg',
            IMAGETYPE_WEBP => 'webp',
            default => throw new \RuntimeException('Certificate artifact is not a supported image.'),
        };
        // FPDF embeds WebP as JPEG. Preserve the issued pixels, including text and QR edges.
        if ($type === 'webp' || ($type === 'png' && (ord($bytes[24]) > 8 || ord($bytes[28]) !== 0))) {
            $bytes = Image::decodeBinary($bytes)->encode(new PngEncoder)->toString();
            $type = 'png';
        }
        $width = 300.0;
        $height = $width * $image[1] / $image[0];
        $pdf = new FPDF($width >= $height ? 'L' : 'P', 'mm', [$width, $height]);
        $pdf->SetDisplayMode('fullpage');
        $pdf->SetAuthor('Rokn');
        $pdf->SetCreator('Rokn');
        $pdf->SetTitle(UnicodeText::clean('شهادة '.(string) $certificate->course_name, false), true);
        $pdf->SetSubject('شهادة من رُكن', true);
        $pdf->AddPage();
        $pdf->Image('data://image/'.$type.';base64,'.base64_encode($bytes), 0, 0, $width, $height, $type);
        $contents = $pdf->Output('S');
        $filename = DownloadFilename::safe(
            'شهادة رُكن '.(string) $certificate->holder_name,
            'rokn-certificate',
            'pdf'
        );

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => DownloadFilename::disposition($filename),
            'Content-Length' => (string) strlen($contents),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }
}
