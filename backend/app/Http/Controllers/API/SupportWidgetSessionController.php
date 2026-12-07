<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Services\ApiResponseService;
use App\Services\ChatwootSupport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SupportWidgetSessionController
{
    public function __invoke(Request $request, ApiResponseService $responses, ChatwootSupport $support): JsonResponse
    {
        try {
            $response = $responses->success(['open_url' => $support->openUrl($request->user('api'))], 'محادثة الدعم');
        } catch (ConnectionException|RequestException) {
            $response = $responses->error('خدمة المحادثة غير متاحة', 503);
        }

        return $response->header('Cache-Control', 'private, no-store');
    }
}
