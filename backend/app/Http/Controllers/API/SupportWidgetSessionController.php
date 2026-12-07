<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Services\ApiResponseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SupportWidgetSessionController
{
    public function __invoke(Request $request, ApiResponseService $responses): JsonResponse
    {
        $baseUrl = rtrim((string) config('services.chatwoot.url'), '/');
        $websiteToken = (string) config('services.chatwoot.website_token');
        $secret = (string) config('services.chatwoot.identity_secret');
        if ($baseUrl === '' || $websiteToken === '' || $secret === '') {
            return $responses->error('خدمة المحادثة غير متاحة', 503)
                ->header('Cache-Control', 'private, no-store');
        }

        $identifier = 'rokn-user-'.$request->user('api')->getAuthIdentifier();

        return $responses->success([
            'base_url' => $baseUrl,
            'website_token' => $websiteToken,
            'user' => [
                'identifier' => $identifier,
                'identifier_hash' => hash_hmac('sha256', $identifier, $secret),
            ],
        ], 'محادثة الدعم')->header('Cache-Control', 'private, no-store');
    }
}
