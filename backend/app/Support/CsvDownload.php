<?php

declare(strict_types=1);

namespace App\Support;

use League\Csv\Bom;
use League\Csv\Writer;
use SplTempFileObject;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CsvDownload
{
    /** @param callable(Writer): bool $write Returns true if another matching row was omitted. */
    public static function bounded(string $filename, callable $write): StreamedResponse
    {
        // The filename is sent before the body. Spool once so it describes the rows actually read.
        $file = new SplTempFileObject;
        $csv = Writer::from($file)->setEscape('');
        $partial = $write($csv);

        return response()->streamDownload(static function () use ($file): void {
            echo Bom::Utf8->value;
            $file->rewind();
            $file->fpassthru();
        }, $partial ? 'partial-تصدير-جزئي-'.$filename : $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function open(): Writer
    {
        $writer = Writer::from('php://output', 'wb')->setEscape('');
        echo Bom::Utf8->value;

        return $writer;
    }
}
