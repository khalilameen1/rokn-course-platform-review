<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ClientEvent;
use App\Services\ApiResponseService;
use App\Support\BusinessClock;
use App\Support\ClientDiagnostics;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ClientEventController extends Controller
{
    private const FIELDS = [
        'client_event_id',
        'event_name',
        'severity',
        'app_version',
        'build_number',
        'platform',
        'os_major',
        'device_tier',
        'network_type',
        'screen_key',
        'error_code',
        'error_fingerprint',
        'endpoint',
        'request_id',
        'occurred_at',
    ];

    public function __construct(private readonly ApiResponseService $responses) {}

    public function store(Request $request): JsonResponse
    {
        $unknownFields = array_values(array_diff(array_keys($request->all()), self::FIELDS));
        if ($unknownFields !== []) {
            // Client events use a closed schema so private data cannot slip in.
            throw ValidationException::withMessages([
                'payload' => ['Unsupported client-event fields: '.implode(', ', $unknownFields)],
            ]);
        }

        $data = $request->validate([
            'client_event_id' => ['required', 'uuid'],
            'event_name' => ['required', Rule::in(array_keys(config('learner_contracts.client_events')))],
            'severity' => ['sometimes', Rule::in(['info', 'warning', 'error', 'fatal'])],
            'app_version' => ['nullable', 'string', 'max:32', 'regex:/^[0-9A-Za-z._-]+$/'],
            'build_number' => ['nullable', 'integer', 'min:1', 'max:'.config('learner_contracts.diagnostic_build.maximum')],
            'platform' => ['required', Rule::in(['android', 'ios'])],
            'os_major' => ['nullable', 'integer', 'min:1', 'max:255'],
            'device_tier' => ['sometimes', Rule::in(ClientDiagnostics::DEVICE_TIERS)],
            'network_type' => ['nullable', Rule::in(ClientDiagnostics::NETWORK_TYPES)],
            'screen_key' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9._-]+$/'],
            'error_code' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z0-9._-]+$/'],
            'error_fingerprint' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'endpoint' => ['nullable', 'string', 'max:160', 'regex:/^\/[a-z0-9._:\/-]+$/'],
            'request_id' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/'],
            'occurred_at' => ['required', 'date', 'after_or_equal:-7 days'],
        ]);

        $userId = null;
        if (trim((string) $request->bearerToken()) !== '') {
            try {
                $userId = auth('api')->id();
            } catch (Throwable) {
                // An expired login may itself be the failure being reported.
            }
        }

        $receivedAt = BusinessClock::utcNow();
        $occurredAt = CarbonImmutable::parse($data['occurred_at'])->utc();
        if ($occurredAt->gt($receivedAt->addMinutes(5))) {
            $occurredAt = $receivedAt;
        }

        try {
            ClientEvent::query()->firstOrCreate(
                ['client_event_id' => $data['client_event_id']],
                [
                    'event_name' => $data['event_name'],
                    'severity' => $data['severity'] ?? 'info',
                    'app_version' => $data['app_version'] ?? null,
                    'build_number' => $data['build_number'] ?? null,
                    'platform' => $data['platform'],
                    'os_major' => $data['os_major'] ?? null,
                    'device_tier' => $data['device_tier'] ?? 'unknown',
                    'network_type' => $data['network_type'] ?? null,
                    'screen_key' => $data['screen_key'] ?? null,
                    'error_code' => $data['error_code'] ?? null,
                    'error_fingerprint' => $data['error_fingerprint'] ?? null,
                    'endpoint' => $data['endpoint'] ?? null,
                    'request_id' => $data['request_id'] ?? null,
                    'user_id' => $userId,
                    'occurred_at' => $occurredAt,
                    'received_at' => $receivedAt,
                ]
            );
        } catch (QueryException $exception) {
            Log::warning('Client event could not be persisted', [
                'event_name' => $data['event_name'],
                'sql_state' => $exception->errorInfo[0] ?? null,
            ]);

            // The client outbox retries 5xx. Returning a false 202 here made a
            // database outage silently erase the only evidence of the outage.
            return $this->responses->error(
                'تعذر حفظ الحدث الآن',
                503,
                ['accepted' => false, 'retryable' => true],
                ['accepted' => false, 'retryable' => true]
            );
        }

        return $this->responses->success(['accepted' => true], 'تم حفظ الحدث', 202, ['accepted' => true]);
    }
}
