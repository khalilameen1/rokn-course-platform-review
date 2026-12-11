<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\PortfolioMediaResource;
use App\Http\Responses\PortfolioMediaRedirect;
use App\Models\User;
use App\Services\PublicPortfolioService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Routes require both admin-only authorization and the dashboard MFA guard. */
final class PortfolioPreviewController extends Controller
{
    public function show(User $user, PublicPortfolioService $portfolios): Response
    {
        return response()->view('portfolio.public', [
            'portfolio' => $portfolios->adminPreview($user),
            'isAdminPreview' => true,
        ])->withHeaders($this->headers());
    }

    public function media(User $user, string $mediaId, PublicPortfolioService $portfolios, Request $request): RedirectResponse
    {
        $media = $portfolios->adminPreviewMedia($user, $mediaId,
            is_string($request->query('revision')) ? $request->query('revision') : '',
            is_string($request->query('snapshot')) ? $request->query('snapshot') : ''
        );
        abort_unless($media, 404);
        $payload = (new PortfolioMediaResource($media))->resolve();
        PortfolioMediaRedirect::requireReady($payload['status']);
        $url = ($payload['file_type'] ?? null) === 'video'
            ? ($payload['video_url'] ?? null) : ($payload['image_url'] ?? null);

        return PortfolioMediaRedirect::to($url)->withHeaders($this->headers());
    }

    private function headers(): array
    {
        return [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Referrer-Policy' => 'no-referrer',
        ];
    }
}
