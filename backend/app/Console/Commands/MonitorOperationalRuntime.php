<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\OperationalIncidentMail;
use App\Services\OperationalIncidentMonitor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MonitorOperationalRuntime extends Command
{
    protected $signature = 'ops:monitor-runtime';

    protected $description = 'Detect, deduplicate and escalate silent runtime failures';

    public function handle(OperationalIncidentMonitor $monitor, OperationalIncidentMail $incidentMail): int
    {
        try {
            $result = $monitor->reconcileIncidents();
        } catch (Throwable $exception) {
            Log::critical('Operational runtime monitor could not inspect the platform.', [
                'exception' => $exception::class,
                'error_fingerprint' => hash('sha256', $exception->getMessage()),
            ]);

            return self::FAILURE;
        }

        foreach ($result['alerts'] as $incident) {
            Log::log($incident->severity === 'critical' ? 'critical' : 'warning', $incident->summary, [
                'incident_code' => $incident->code,
                'category' => $incident->category,
                'affected_count' => $incident->affected_count,
                'first_seen_at' => $incident->first_seen_at?->toIso8601String(),
            ]);
        }
        foreach ($result['resolved'] as $incident) {
            Log::info('Operational incident resolved.', [
                'incident_code' => $incident->code,
                'affected_count' => $incident->affected_count,
            ]);
        }

        $incidentMail->sendDue();

        return self::SUCCESS;
    }
}
