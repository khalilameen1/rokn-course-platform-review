<?php

namespace App\Http\Middleware;

use App\Support\TrustedProxyDefinition;
use Closure;
use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * @var array|string
     */
    protected $proxies;

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;

    public function handle(Request $request, Closure $next)
    {
        $configured = array_values(array_filter(array_map(
            static fn ($proxy): string => trim((string) $proxy),
            (array) config('trusted_proxies.proxies', [])
        )));

        // Laravel Cloud keeps the app origin private but its edge addresses
        // are not a customer-maintained fixed allow-list. In that topology,
        // trusting the cloud edge is required for real client IPs, per-user
        // throttles, secure redirects and audit evidence. The second explicit
        // flag prevents `*` becoming an accidental default elsewhere.
        $dynamicCloudEdge = TrustedProxyDefinition::usesDynamicEdge($configured);
        $this->proxies = $dynamicCloudEdge
            ? '*'
            : array_values(array_filter(
                $configured,
                TrustedProxyDefinition::accepts(...)
            ));

        return parent::handle($request, $next);
    }
}
