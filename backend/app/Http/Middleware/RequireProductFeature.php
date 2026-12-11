<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\ApiResponseService;
use App\Services\ProductFeatureFlagService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireProductFeature
{
    public function __construct(private ProductFeatureFlagService $features, private ApiResponseService $responses) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if ($feature === 'checkout' && (bool) config('operations.disaster_recovery_mode', false)) {
            return $this->responses->error("الدفع غير متاح الآن\nيمكنك متابعة محتواك الحالي", 503,
                additional: ['code' => 'recovery_in_progress', 'feature' => $feature], headers: ['Retry-After' => '300']);
        }

        $subject = $this->features->subjectForRequest($request);
        if (! $this->features->enabled($feature, $subject)) {
            return $this->responses->error('الميزة دي مش متاحة دلوقتي', 503,
                additional: ['code' => 'feature_temporarily_unavailable', 'feature' => $feature]);
        }

        return $next($request);
    }
}
