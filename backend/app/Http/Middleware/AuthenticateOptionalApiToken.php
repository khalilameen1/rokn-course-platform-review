<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

/**
 * Allow a true guest request, but never silently downgrade a presented,
 * expired account credential into guest access.
 * An expired token on course details must not show purchase controls to an enrolled learner.
 */
final readonly class AuthenticateOptionalApiToken
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (trim((string) $request->bearerToken()) === '') {
            return $next($request);
        }

        if (! auth('api')->user()) {
            throw new AuthenticationException(guards: ['api']);
        }

        return $next($request);
    }
}
