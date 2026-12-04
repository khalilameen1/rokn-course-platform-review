<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AppReleasePolicyService;
use App\Support\AppLinkIdentity;
use Illuminate\Http\JsonResponse;

final class AppAssociationController extends Controller
{
    public function __construct(private readonly AppReleasePolicyService $releasePolicy) {}

    public function android(): JsonResponse
    {
        $identity = AppLinkIdentity::configured();
        abort_unless($identity->androidReady(), 404);

        return response()->json([[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => $identity->androidPackage,
                'sha256_cert_fingerprints' => $identity->fingerprints,
            ],
        ]], 200, $this->headers(), JSON_UNESCAPED_SLASHES);
    }

    public function apple(): JsonResponse
    {
        $identity = AppLinkIdentity::configured();
        abort_unless($identity->appleReady(), 404);

        return response()->json([
            'applinks' => [
                'apps' => [],
                'details' => array_map(static fn (string $appId): array => [
                    'appID' => $appId,
                    'paths' => [
                        '/home',
                        '/profile',
                        '/saved',
                        '/profile/saved',
                        '/profile/certificates',
                        '/profile/portfolio',
                        '/wallet',
                        '/contact',
                        '/support/*',
                        '/course/*',
                    ],
                ], $identity->appleIds),
            ],
        ], 200, $this->headers(), JSON_UNESCAPED_SLASHES);
    }

    private function headers(): array
    {
        return [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'public, max-age=3600, stale-while-revalidate=86400',
            'X-Content-Type-Options' => 'nosniff',
            'X-Rokn-Mobile-Contract' => (string) max(1, (int) config('mobile_contract.current_version', 1)),
            'X-Rokn-App-Identity' => $this->releasePolicy->publicContractIdentity(),
        ];
    }
}
