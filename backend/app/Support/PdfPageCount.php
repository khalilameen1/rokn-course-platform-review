<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\Process\Process;

final class PdfPageCount
{
    public static function fromPath(string $path): ?int
    {
        return self::read($path, null);
    }

    public static function fromBytes(string $bytes): ?int
    {
        return self::read('-', $bytes);
    }

    private static function read(string $source, ?string $input): ?int
    {
        $process = new Process(['pdfinfo', $source], env: ['LC_ALL' => 'C'], input: $input, timeout: 5);
        $process->run();
        if (in_array($process->getExitCode(), [127, 9009], true)) {
            throw new \RuntimeException('Poppler pdfinfo is unavailable.');
        }

        if (! $process->isSuccessful() || ! preg_match('/^Pages:\s+([1-9]\d*)\s*$/m', $process->getOutput(), $match)) {
            return null;
        }

        return (int) $match[1];
    }
}
