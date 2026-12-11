<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\OperationalHealthReadiness;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OperationalHealthController extends Controller
{
    public function __construct(private readonly OperationalHealthReadiness $readiness) {}

    public function live(): JsonResponse
    {
        $time = now()->toIso8601String();

        return response()->json([
            'status' => 'ok',
            'success' => true,
            'message' => 'Service is live',
            'data' => [
                'health_status' => 'ok',
                'time' => $time,
            ],
            'time' => $time,
        ]);
    }

    public function ready(): JsonResponse
    {
        $checks = $this->readiness->trafficChecks();

        // Traffic readiness answers one question only: can this instance serve
        // the app now? Cache and OAuth handoff are independently degradable;
        // making either one a load-balancer gate turns a provider incident into
        // a blank guest catalogue. Launch readiness below remains the strict
        // all-capabilities gate used before a release.
        $ready = $checks['database']
            && $checks['critical_schema']
            && $checks['social_oauth_storage'];

        $status = $ready ? 'ready' : 'unavailable';
        $time = now()->toIso8601String();

        return response()->json([
            'status' => $status,
            'success' => $ready,
            'message' => $ready ? 'Service is ready' : 'Service is unavailable',
            'data' => [
                'health_status' => $status,
                'checks' => $checks,
                'time' => $time,
            ],
            'checks' => $checks,
            'time' => $time,
        ], $ready ? 200 : 503);
    }

    /**
     * Deployment/launch gate. Unlike traffic readiness, this deliberately
     * fails when a configured product capability is incomplete. Load
     * balancers must use /health/ready, not this endpoint.
     */
    public function launchReady(Request $request): JsonResponse
    {
        $report = $this->readiness->launchReport();
        $ready = $report['ready'];

        $status = $ready ? 'launch_ready' : 'launch_blocked';
        $time = now()->toIso8601String();
        if (! $this->mayReadLaunchDetails($request)) {
            // The verdict stays public for deploy gates; which provider is
            // missing or broken is operator information.
            return response()->json([
                'status' => $status,
                'success' => $ready,
                'message' => $ready ? 'Launch checks passed' : 'Launch checks failed',
                'data' => ['health_status' => $status, 'time' => $time],
                'time' => $time,
            ], $ready ? 200 : 503);
        }

        return response()->json([
            'status' => $status,
            'success' => $ready,
            'message' => $ready ? 'Launch checks passed' : 'Launch checks failed',
            'data' => [
                'health_status' => $status,
                'checks' => $report['checks'],
                'optional_checks' => $report['optional_checks'],
                'mobile_release' => $report['mobile_release'],
                'time' => $time,
            ],
            'checks' => $report['checks'],
            'optional_checks' => $report['optional_checks'],
            'time' => $time,
        ], $ready ? 200 : 503);
    }

    private function mayReadLaunchDetails(Request $request): bool
    {
        $token = (string) config('operations.health_token', '');

        return $token !== ''
            && hash_equals($token, (string) $request->header('X-Health-Token', ''));
    }
}
