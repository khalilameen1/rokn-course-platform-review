<?php

declare(strict_types=1);

namespace App\Support;

use ArPHP\I18N\Arabic;

final class CertificateText
{
    public static function shape(string $text): string
    {
        $text = UnicodeText::clean($text, false);
        if (! preg_match('/\p{Arabic}/u', $text)) {
            return $text;
        }
        $arabic = new Arabic;
        $positions = $arabic->arIdentify($text);
        for ($i = count($positions) - 1; $i >= 1; $i -= 2) {
            $start = $positions[$i - 1];
            $length = $positions[$i] - $start;
            $part = substr($text, $start, $length);
            // Layout owns wrapping; ArPHP must preserve each measured line.
            $text = substr_replace($text, $arabic->utf8Glyphs($part, mb_strlen($part, 'UTF-8') + 1), $start, $length);
        }

        return $text;
    }
}
