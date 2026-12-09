<?php

declare(strict_types=1);

namespace App\Traits;

use App\Support\RoknLocale;

trait ResolvesLocalizedAttributes
{
    /** Partial selects without translations retain the raw selected attribute. */
    protected function localizedValueOrRaw(string $arabic, string $english, string $raw): mixed
    {
        if (! array_key_exists($arabic, $this->attributes) && ! array_key_exists($english, $this->attributes)) {
            return $this->attributes[$raw] ?? null;
        }

        return $this->localizedValue($arabic, $english, $raw);
    }

    /**
     * Resolve a localized value without treating null, whitespace or an empty
     * translation as content. Legacy columns may be supplied last as a final
     * compatibility fallback.
     */
    protected function localizedValue(string $arabic, string $english, string ...$legacy): ?string
    {
        $attributes = RoknLocale::isArabic()
            ? [$arabic, $english, ...$legacy]
            : [$english, $arabic, ...$legacy];

        foreach ($attributes as $attribute) {
            $value = trim((string) ($this->attributes[$attribute] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
