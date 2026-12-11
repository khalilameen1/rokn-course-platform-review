<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiInputAttachment;
use App\Support\DownloadFilename;
use App\Support\OfficeDocumentText;
use App\Support\PdfPageCount;
use App\Support\UnicodeText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UnexpectedValueException;
use ZipArchive;

final class AiAttachmentContent
{
    /** Office package bounds shared with the upload gate (isGenuineOoxml). */
    private const MAX_PACKAGE_ENTRIES = 10000;

    private const MAX_PACKAGE_BYTES = 104857600;

    /** Largest XML part any reader may parse, and all XML parts together. */
    private const MAX_PART_BYTES = 2097152;

    private const MAX_TEXT_PARTS_BYTES = 8388608;

    private const MAX_SLIDES = 100;

    private const OOXML_CONTAINER_MIME_TYPES = [
        'application/zip',
        'application/x-zip-compressed',
        'application/octet-stream',
    ];

    /** @return list<string> */
    public function allowedMimeTypes(): array
    {
        return config('learner_contracts.coach_attachment_types');
    }

    /** @param list<string>|null $allowed @return list<string> */
    public function requestMimeTypes(?array $allowed = null): array
    {
        return array_values(array_unique([
            ...($allowed ?? $this->allowedMimeTypes()),
            ...self::OOXML_CONTAINER_MIME_TYPES,
        ]));
    }

    public function allowsMimeType(string $mime): bool
    {
        return in_array($mime, $this->allowedMimeTypes(), true);
    }

    /** Fileinfo reports valid OOXML packages as application/zip on some hosts. */
    public function canonicalMime(UploadedFile $file): ?string
    {
        $detected = strtolower(trim((string) $file->getMimeType()));
        $extension = strtolower(trim((string) $file->getClientOriginalExtension()));
        $officeMime = match ($extension) {
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            default => null,
        };

        if ($officeMime !== null) {
            if (! in_array($detected, [
                $officeMime,
                ...self::OOXML_CONTAINER_MIME_TYPES,
            ], true)) {
                return null;
            }

            return $this->isGenuineOoxml($file, $extension) ? $officeMime : null;
        }

        return $this->allowsMimeType($detected) ? $detected : null;
    }

    public function canonicalExtension(string $mime): string
    {
        return match (strtolower(trim($mime))) {
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => '',
        };
    }

    private function isGenuineOoxml(UploadedFile $file, string $extension): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return false;
        }
        $path = $file->getRealPath();
        if (! is_string($path) || $path === '' || ! is_readable($path)) {
            return false;
        }
        $signature = file_get_contents($path, false, null, 0, 4);
        if (! is_string($signature) || ! in_array($signature, ["PK\x03\x04", "PK\x05\x06"], true)) {
            return false;
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            return false;
        }
        try {
            if ($zip->numFiles < 3 || $zip->numFiles > self::MAX_PACKAGE_ENTRIES) {
                return false;
            }
            $main = $extension === 'docx' ? 'word/document.xml' : 'ppt/presentation.xml';
            if ($zip->locateName('[Content_Types].xml') === false
                || $zip->locateName('_rels/.rels') === false
                || $zip->locateName($main) === false) {
                return false;
            }
            $expandedBytes = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                if ($name === '' || str_contains($name, '\\')
                    || str_starts_with($name, '/')
                    || preg_match('#(?:^|/)\.\.(?:/|$)#', $name) === 1) {
                    return false;
                }
                $stat = $zip->statIndex($index);
                $expandedBytes += max(0, (int) ($stat['size'] ?? 0));
                if ($expandedBytes > self::MAX_PACKAGE_BYTES) {
                    return false;
                }
            }
            $typesStat = $zip->statName('[Content_Types].xml');
            if (! is_array($typesStat) || (int) ($typesStat['size'] ?? 0) > 1048576) {
                return false;
            }
            $types = $zip->getFromName('[Content_Types].xml');
            $marker = $extension === 'docx'
                ? 'wordprocessingml.document.main+xml'
                : 'presentationml.presentation.main+xml';
            $relationships = $zip->getFromName('_rels/.rels');
            $mainXml = $zip->getFromName($main);

            return is_string($types)
                && str_contains($types, $marker)
                && is_string($relationships)
                && str_contains($relationships, 'officeDocument')
                && str_contains($relationships, $main)
                && is_string($mainXml)
                && OfficeDocumentText::hasPackageRoot($mainXml, $extension === 'docx');
        } finally {
            $zip->close();
        }
    }

    /** @return list<array<string,mixed>> */
    public function providerParts(Collection $attachments, bool $preserveFullText = false): array
    {
        $parts = [];
        $maxBytes = max(1024, (int) config('openrouter.attachment_provider_max_bytes', 8388608));
        foreach ($attachments as $attachment) {
            $disk = Storage::disk((string) $attachment->storage_disk);
            if ((int) $attachment->size_bytes > $maxBytes || ! $disk->exists($attachment->storage_path)) {
                throw new UnexpectedValueException('AI attachment is unavailable or exceeds the provider limit.');
            }
            $bytes = $disk->get($attachment->storage_path);
            if (! is_string($bytes) || $bytes === '') {
                throw new UnexpectedValueException('AI attachment is empty or unreadable.');
            }
            $mime = strtolower((string) $attachment->mime_type);
            if (str_starts_with($mime, 'image/')) {
                $parts[] = [
                    'type' => 'image_url',
                    'image_url' => ['url' => "data:{$mime};base64,".base64_encode($bytes)],
                ];

                continue;
            }
            if ($mime === 'text/plain') {
                $plain = $this->safeExtractedText($bytes, $preserveFullText);
                $parts[] = [
                    'type' => 'text',
                    'text' => "FILE {$attachment->original_file_name}\n"
                        .$plain,
                ];

                continue;
            }
            if ($mime === 'application/pdf') {
                $parts[] = [
                    'type' => 'file',
                    'file' => [
                        'filename' => (string) $attachment->original_file_name,
                        'file_data' => "data:{$mime};base64,".base64_encode($bytes),
                    ],
                ];

                continue;
            }
            $text = $this->officeTextFromBytes($bytes, $mime, $preserveFullText);
            $text = $this->safeExtractedText($text, $preserveFullText);
            $parts[] = [
                'type' => 'text',
                'text' => "FILE {$attachment->original_file_name}\n".$text,
            ];
        }

        return $parts;
    }

    /** Validate/count local submission text before admission using the review extraction contract. */
    public function reviewInputCharacterCount(UploadedFile $file): int
    {
        $mime = (string) $this->canonicalMime($file);
        if (str_starts_with($mime, 'image/') || $mime === 'application/pdf') {
            return 0;
        }
        $bytes = file_get_contents($file->getRealPath());
        if (! is_string($bytes)) {
            throw new UnexpectedValueException('Attachment cannot be read.');
        }
        $text = $this->safeExtractedText($mime === 'text/plain'
            ? $bytes : $this->officeTextFromBytes($bytes, $mime, true), true);
        $name = DownloadFilename::safe($file->getClientOriginalName(), 'project-submission', $this->canonicalExtension($mime));

        return mb_strlen("FILE {$name}\n".$text);
    }

    public function estimatedInputTokens(Collection $attachments): int
    {
        return (int) $attachments->sum(function (AiInputAttachment $attachment): int {
            $disk = Storage::disk((string) $attachment->storage_disk);
            if (! $disk->exists((string) $attachment->storage_path)) {
                throw new UnexpectedValueException('AI attachment is unavailable.');
            }
            $bytes = $disk->get((string) $attachment->storage_path);
            if (! is_string($bytes) || $bytes === '') {
                throw new UnexpectedValueException('AI attachment is unreadable.');
            }

            return $this->estimateSemanticTokens(
                strtolower((string) $attachment->mime_type),
                $bytes
            );
        });
    }

    public function estimatedUploadedFileTokens(UploadedFile $file): int
    {
        $bytes = file_get_contents($file->getRealPath());
        if (! is_string($bytes) || $bytes === '') {
            throw new UnexpectedValueException('AI attachment is unreadable.');
        }
        $mime = $this->canonicalMime($file);
        if ($mime === null) {
            throw new UnexpectedValueException('Unsupported AI attachment type.');
        }

        return $this->estimateSemanticTokens($mime, $bytes);
    }

    private function estimateSemanticTokens(string $mime, string $bytes): int
    {
        if (str_starts_with($mime, 'image/')) {
            $dimensions = @getimagesizefromstring($bytes);
            if (! is_array($dimensions)) {
                throw new UnexpectedValueException('AI image dimensions are unreadable.');
            }
            // Claude's published vision cost: about width x height / 750
            // tokens after the provider scales the long edge to 2576px,
            // capped near 4784 tokens per image. A 512px tile count (another
            // vendor's scheme) priced one 12MP phone photo at 10,660 tokens
            // and stopped Plus reports before any request was sent.
            $width = max(1, (int) $dimensions[0]);
            $height = max(1, (int) $dimensions[1]);
            $scale = min(1, 2576 / max($width, $height));

            return min(4784, max(1, (int) ceil(($width * $scale) * ($height * $scale) / 750)));
        }
        if ($mime === 'application/pdf') {
            $pages = PdfPageCount::fromBytes($bytes)
                ?? throw new UnexpectedValueException('AI PDF page count is unreadable.');

            return min(60000, 300 + ($pages * 1100));
        }
        if ($mime === 'text/plain') {
            return max(80, (int) ceil(mb_strlen($this->safeExtractedText($bytes)) / 3.2));
        }
        $text = $this->safeExtractedText($this->officeTextFromBytes($bytes, $mime));

        return max(100, (int) ceil(mb_strlen($text) / 3.2));
    }

    /**
     * Apache Tika extracts Word text and reads PowerPoint slides in presentation order.
     * The package is bounded before any reader opens it: at most 10000 entries
     * and 100 MB expanded (the upload gate's limits), every XML part at most
     * 2 MB and all XML parts together at most 8 MB, and at most 100 slides.
     * Full-text review refuses unsupported sizes; previews cap the slide count.
     */
    private function officeTextFromBytes(string $bytes, string $mime, bool $preserveFullText = false): string
    {
        if (! class_exists(ZipArchive::class) || $bytes === '') {
            return '';
        }
        $temporary = tempnam(sys_get_temp_dir(), 'rokn-ai-');
        if (! is_string($temporary)) {
            return '';
        }
        $zip = new ZipArchive;
        $open = false;
        try {
            file_put_contents($temporary, $bytes);
            if ($zip->open($temporary) !== true) {
                return '';
            }
            $open = true;
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_PACKAGE_ENTRIES) {
                return '';
            }
            $sizes = [];
            $packageBytes = 0;
            $xmlBytes = 0;
            $oversizedXml = false;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $size = is_array($stat) ? max(0, (int) ($stat['size'] ?? 0)) : 0;
                $name = is_array($stat) ? (string) $stat['name'] : '';
                $sizes[$name] = $size;
                $packageBytes += $size;
                if ($packageBytes > self::MAX_PACKAGE_BYTES) {
                    return '';
                }
                if (preg_match('/\.(?:xml|rels)$/i', $name) === 1) {
                    $xmlBytes += $size;
                    $oversizedXml = $oversizedXml || $size > self::MAX_PART_BYTES;
                }
            }
            $readerFits = ! $oversizedXml && $xmlBytes <= self::MAX_TEXT_PARTS_BYTES;

            if ($mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
                if (! $readerFits || ($sizes['word/document.xml'] ?? 0) <= 0) {
                    if ($preserveFullText) {
                        throw new UnexpectedValueException('The whole document cannot be extracted within the review limit.');
                    }

                    return '';
                }
                $zip->close();
                $open = false;

                try {
                    return OfficeDocumentText::word($temporary);
                } catch (Throwable) {
                    return '';
                }
            }

            if (! $readerFits) {
                if ($preserveFullText) {
                    throw new UnexpectedValueException('The whole presentation exceeds the review extraction limit.');
                }

                return '';
            }
            $zip->close();
            $open = false;

            return OfficeDocumentText::presentation($temporary, self::MAX_SLIDES, $preserveFullText);
        } finally {
            if ($open) {
                $zip->close();
            }
            @unlink($temporary);
        }
    }

    private function safeExtractedText(string $bytes, bool $preserveFullText = false): string
    {
        if ($bytes === '' || ! mb_check_encoding($bytes, 'UTF-8')) {
            throw new UnexpectedValueException('Attachment text encoding is unsupported.');
        }
        $text = UnicodeText::clean((string) preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $bytes
        ));
        $text = trim($preserveFullText ? $text : mb_substr($text, 0, 30000));
        if ($text === '') {
            throw new UnexpectedValueException('Attachment contains no readable text.');
        }

        return $text;
    }
}
