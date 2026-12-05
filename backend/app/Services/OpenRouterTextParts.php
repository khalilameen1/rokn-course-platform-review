<?php

declare(strict_types=1);

namespace App\Services;

final class OpenRouterTextParts
{
    /** @return list<string> Raw fragments preserve spaces between streaming deltas. */
    public static function visible(mixed $content): array
    {
        if (is_string($content)) {
            return [$content];
        }

        $parts = [];
        foreach (is_array($content) ? $content : [] as $part) {
            if (is_string($part)) {
                $parts[] = $part;
            } elseif (is_array($part) && is_string($part['text'] ?? null)) {
                $type = strtolower(trim((string) ($part['type'] ?? '')));
                if (in_array($type, ['', 'text', 'output_text'], true)) {
                    $parts[] = $part['text'];
                }
            }
        }

        return $parts;
    }
}
