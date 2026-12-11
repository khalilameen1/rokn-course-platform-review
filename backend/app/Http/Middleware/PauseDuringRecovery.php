<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\ApiResponseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PauseDuringRecovery
{
    public function __construct(private readonly ApiResponseService $responses) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('operations.disaster_recovery_mode', false)) {
            return $next($request);
        }

        if ($request->is('api/v1/*') && in_array('auth:api', $request->route()?->gatherMiddleware() ?? [], true)) {
            return $this->responses->error(
                "الإجراء ده مش متاح مؤقتًا بسبب الصيانة\nتقدر تتابع تصفح المحتوى",
                503,
                additional: ['code' => 'recovery_in_progress'],
                headers: ['Retry-After' => '300'],
            );
        }

        return response()->json([
            'status' => 503,
            'success' => false,
            'code' => 'recovery_in_progress',
        ], 503, ['Retry-After' => '300']);
    }
}
