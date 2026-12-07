<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\ApiResponseService;
use Closure;
use Illuminate\Http\Request;

/**
 * Allow a true guest request, but never silently downgrade a presented,
 * expired account credential into guest access.
 * An expired token on course details must not show purchase controls to an enrolled learner.
 */
final readonly class AuthenticateOptionalApiToken
{
    public function __construct(private ApiResponseService $responses) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (trim((string) $request->bearerToken()) === '') {
            return $next($request);
        }

        if (! auth('api')->user()) {
            return $this->responses->error(
                "انتهت جلسة الدخول\nسجّل الدخول مرة أخرى",
                401,
                null,
                ['code' => 'session_expired']
            );
        }

        return $next($request);
    }
}
