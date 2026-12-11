<?php

declare(strict_types=1);

namespace App\Traits;

use App\Support\AdminAuditChangeRecorder;
use App\Support\StaffAuditChanges;
use Illuminate\Support\Collection;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

trait RecordsStaffChanges
{
    use LogsActivity {
        shouldLogEvent as private libraryShouldLogEvent;
    }

    public static function bootRecordsStaffChanges(): void
    {
        if (! collect(static::$changesPipes)->contains(fn ($pipe): bool => $pipe instanceof StaffAuditChanges)) {
            static::addLogChange(new StaffAuditChanges);
        }
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('staff-changes')
            ->logOnly(AdminAuditChangeRecorder::fieldsFor($this))
            ->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    protected function shouldLogEvent(string $eventName): bool
    {
        return AdminAuditChangeRecorder::isRecording() && $this->libraryShouldLogEvent($eventName);
    }

    protected static function eventsToBeRecorded(): Collection
    {
        return collect(['created', 'updated', 'deleted']);
    }
}
