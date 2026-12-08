<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\BunnyDeliveryService;
use App\Services\PortfolioMediaReadinessService;
use App\Services\PublicPortfolioService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PublicPortfolioMediaController extends Controller
{
    private const RETRY_HEADERS = ['Retry-After' => '45', 'Cache-Control' => 'no-store'];

    /** Signed URLs are identical within one bucket so browsers and the CDN can reuse them. */
    private const SIGNING_BUCKET_SECONDS = 3600;

    /** Give the CDN signature this much lifetime beyond the signing bucket. */
    private const SIGNATURE_GRACE_SECONDS = 600;

    public function portfolio(
        string $slug,
        string $mediaId,
        PublicPortfolioService $portfolios,
        BunnyDeliveryService $delivery,
        PortfolioMediaReadinessService $readiness,
        Request $request
    ): RedirectResponse {
        $media = $portfolios->mediaForPortfolio($slug, $mediaId,
            is_string($request->query('revision')) ? $request->query('revision') : '',
            is_string($request->query('snapshot')) ? $request->query('snapshot') : ''
        );
        abort_if(! $media || ! $media->file_path, 404);
        $variant = $request->query('variant');
        abort_unless($variant === null || $variant === ($media->file_type === 'image' ? 'cover' : 'poster'), 404);

        $bucket = self::SIGNING_BUCKET_SECONDS;
        $grace = self::SIGNATURE_GRACE_SECONDS;
        $url = null;
        if ($media->file_type === 'image') {
            $url = $delivery->storageUrl((string) ($variant === 'cover' ? ($media->thumbnail_path ?: $media->file_path) : $media->file_path), $grace, $bucket);
        } elseif ($media->file_type === 'video' && $variant === 'poster') {
            $url = $delivery->videoThumbnail((string) $media->file_path, 'thumbnail.jpg', $bucket)['url'] ?? null;
        } elseif ($media->file_type === 'video') {
            $status = $readiness->presentation($media)['status'];
            abort_if($status === 'failed', 404);
            abort_unless($status === 'ready', 503, '', self::RETRY_HEADERS);
            $url = $delivery->videoEmbed((string) $media->file_path, $grace, $bucket)['url'] ?? null;
        }
        abort_unless(is_string($url) && str_starts_with($url, 'https://'), 503, '', self::RETRY_HEADERS);

        // Match the share page: every new request must check whether the
        // owner hid the project or the publication was suspended.
        return redirect()
            ->away($url, 302)
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Cache-Control', 'no-store, max-age=0')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
