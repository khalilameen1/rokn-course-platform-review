<?php

declare(strict_types=1);

namespace App\Support;

use League\Csv\Bom;
use League\Csv\Writer;

final class CsvDownload
{
    public static function open(): Writer
    {
        $writer = Writer::from('php://output', 'wb')->setEscape('');
        echo Bom::Utf8->value;

        return $writer;
    }
}
