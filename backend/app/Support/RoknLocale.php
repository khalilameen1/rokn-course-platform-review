<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * The only locale boundary used by HTTP presentation code.
 *
 * API payload values stay machine-readable. This class only decides which
 * human translation is selected and never lets an arbitrary header value
 * become an application locale or a cache dimension.
 */
final class RoknLocale
{
    public const ARABIC = 'ar';

    public const ENGLISH = 'en';

    /** @return self::ARABIC|self::ENGLISH|null */
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $preferred = null;
        $highestQuality = 0.0;
        // Keep the strongest occurrence of a repeated language and the first on ties.
        foreach (HeaderUtils::split(strtolower($value), ',;=') as $parts) {
            $language = explode('-', str_replace('_', '-', array_shift($parts)[0] ?? ''), 2)[0];
            if (! in_array($language, [self::ARABIC, self::ENGLISH], true)) {
                continue;
            }

            $weight = HeaderUtils::combine($parts)['q'] ?? '1';
            if (! is_string($weight) || ! preg_match('/^(?:0(?:\\.\\d+)?|1(?:\\.0+)?)$/D', $weight)) {
                continue;
            }

            if ((float) $weight > $highestQuality) {
                $preferred = $language;
                $highestQuality = (float) $weight;
            }
        }

        return $preferred;
    }

    /** @return self::ARABIC|self::ENGLISH */
    public static function fromRequest(Request $request): string
    {
        return self::normalize($request->header('locale'))
            ?? self::normalize($request->header('Accept-Language'))
            ?? self::normalize((string) config('app.locale', self::ARABIC))
            ?? self::ARABIC;
    }

    public static function applyPublicPageLanguage(Request $request): string
    {
        $requested = self::normalize($request->query('lang'));
        if ($requested !== null) {
            $request->session()->put('locale', $requested);
        }

        $locale = $requested ?? self::normalize($request->session()->get('locale'))
            ?? self::normalize(app()->getLocale()) ?? self::ARABIC;
        app()->setLocale($locale);

        return $locale;
    }

    public static function isArabic(?string $locale = null): bool
    {
        return (self::normalize($locale ?? app()->getLocale()) ?? self::ARABIC) === self::ARABIC;
    }
}
