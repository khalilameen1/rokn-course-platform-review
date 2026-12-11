<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Activity;

final class AdminAuditLog extends Activity
{
    public const LOG_NAME = 'staff';

    protected static function booted(): void
    {
        self::addGlobalScope('staff', fn (Builder $query) => $query->where('log_name', self::LOG_NAME));
    }

    public static function record(?User $actor, ?string $route, string $path, array $properties): void
    {
        $logger = activity(self::LOG_NAME)->withProperties($properties);
        $actor ? $logger->causedBy($actor) : $logger->causedByAnonymous();
        if ($route !== null) {
            $logger->event($route);
        }
        // A request path is data. Encode colons so Spatie cannot expand log placeholders in it.
        $logger->log(str_replace(':', '%3A', $path));
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'causer_id')->withTrashed();
    }
}
