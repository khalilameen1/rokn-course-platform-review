<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Spatie\Activitylog\Contracts\LoggablePipe;
use Spatie\Activitylog\EventLogBag;

/** Collect model changes into the dashboard request's single audit entry. */
final class StaffAuditChanges implements LoggablePipe
{
    public function handle(EventLogBag $event, Closure $next): EventLogBag
    {
        AdminAuditChangeRecorder::recordModelChanges($event->model, $event->event, $event->changes);
        $event->changes = [];

        return $next($event);
    }
}
