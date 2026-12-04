<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiInputAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** A request-local stream for the same file inspectors used by multipart submissions. */
final class StagedProjectFile extends UploadedFile
{
    private function __construct(public readonly AiInputAttachment $attachment, private $temporary)
    {
        parent::__construct(stream_get_meta_data($temporary)['uri'], $attachment->original_file_name,
            $attachment->mime_type, null, true);
    }

    public static function open(AiInputAttachment $attachment): self
    {
        $stream = Storage::disk($attachment->storage_disk)->readStream($attachment->storage_path);
        $temporary = tmpfile();
        if (! is_resource($stream) || ! is_resource($temporary)) {
            throw new RuntimeException('Project attachment unavailable');
        }
        try {
            if (stream_copy_to_stream($stream, $temporary) !== (int) $attachment->size_bytes) {
                throw new RuntimeException('Incomplete project attachment');
            }
        } finally {
            fclose($stream);
        }

        return new self($attachment, $temporary);
    }
}
