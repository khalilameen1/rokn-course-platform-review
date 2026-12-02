<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\UnicodeText;
use PHPUnit\Framework\TestCase;

final class UnicodeTextTest extends TestCase
{
    public function test_length_and_limit_use_whole_display_characters(): void
    {
        $text = "رُ👩‍💻\r\nب";
        self::assertSame(4, UnicodeText::graphemeLength($text));
        self::assertSame('رُ👩‍💻', UnicodeText::limit($text, 2));
        self::assertSame("رُ👩‍💻\r\n", UnicodeText::limit($text, 3));
        self::assertSame($text, UnicodeText::limit($text, 10));
        self::assertSame('', UnicodeText::limit($text, 0));
    }

    public function test_malformed_bytes_are_removed_before_counting_or_truncating(): void
    {
        $text = "رُ\xFFب";
        self::assertSame(2, UnicodeText::graphemeLength($text));
        self::assertSame('رُ', UnicodeText::limit($text, 1));
    }
}
