<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService;
use App\Services\NativeSessionRotationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NativeSessionController extends Controller
{
    public function __construct(
        private readonly NativeSessionRotationService $sessions,
        private readonly ApiResponseService $responses
    ) {}

    public function refresh(Request $request): JsonResponse
    {
        $input = $request->validate([
            'refresh_token' => 'required|string|max:1024',
            'exchange_id' => 'required|uuid:4',
        ]);
        $credentials = $this->sessions->refresh($input['refresh_token'], $input['exchange_id']);

        return ($credentials === null
            ? $this->responses->error('انتهت الجلسة سجّل الدخول من جديد', 401, null, ['code' => 'refresh_token_invalid'])
            : $this->responses->success($credentials, 'تم تجديد الجلسة'))->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request): JsonResponse
    {
        $input = $request->validate(['refresh_token' => 'required|string|max:1024']);
        $this->sessions->revoke($input['refresh_token']);

        return $this->responses->success(['signed_out' => true], 'تم تسجيل الخروج')->header('Cache-Control', 'no-store');
    }
}
