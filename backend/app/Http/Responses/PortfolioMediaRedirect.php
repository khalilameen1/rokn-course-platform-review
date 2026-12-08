<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\RedirectResponse;

final class PortfolioMediaRedirect
{
    private const RETRY_HEADERS = ['Retry-After' => '45', 'Cache-Control' => 'no-store'];

    public static function requireReady(string $status): void
    {
        abort_if($status === 'failed', 404);
        abort_unless($status === 'ready', 503, '', self::RETRY_HEADERS);
    }

    public static function to(?string $url): RedirectResponse
    {
        abort_unless(is_string($url) && str_starts_with($url, 'https://'), 503, '', self::RETRY_HEADERS);

        return redirect()->away($url, 302);
    }
}
