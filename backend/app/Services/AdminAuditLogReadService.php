<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Support\AdminStudentSearch;
use App\Support\BusinessClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Read-only listing of the dashboard audit trail (filter by actor, action and
 * local date; newest first), in the style of Filament/Nova resource tables.
 * Nothing here can edit or delete entries; retention pruning stays in
 * PruneOperationalData.
 */
final class AdminAuditLogReadService
{
    public const ACTION_FILTER_LENGTH = 120;

    /** @return Builder<AdminAuditLog> */
    public function query(array $filters = []): Builder
    {
        $from = ! empty($filters['from']) ? BusinessClock::localDayRangeUtc($filters['from'])[0] : null;
        $toExclusive = ! empty($filters['to']) ? BusinessClock::localDayRangeUtc($filters['to'])[1] : null;
        $action = trim((string) ($filters['action'] ?? ''));

        $actor = empty($filters['actor_id']) ? [] : ['actor_id' => (int) $filters['actor_id']];
        $request = new Request(['filter' => $actor]);
        $logs = QueryBuilder::for(AdminAuditLog::class, $request)
            ->allowedFilters(AllowedFilter::exact('actor_id', 'causer_id'))
            ->getEloquentBuilder();

        return $logs->with([
            'actor' => fn ($actor) => $actor->select(User::displayNameColumns(['id', 'role', 'deleted_at'])),
        ])
            ->when($action !== '', function ($query) use ($action): void {
                $query->where(function ($match) use ($action): void {
                    $escaped = AdminStudentSearch::escape($action);
                    $match->whereRaw("event LIKE ? ESCAPE '!'", [$escaped.'%'])
                        ->orWhereRaw("description LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
                });
            })
            ->when($from, fn ($query, $value) => $query->where('created_at', '>=', $value))
            ->when($toExclusive, fn ($query, $value) => $query->where('created_at', '<', $value))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** @return Collection<int, User> */
    public function actors(): Collection
    {
        return User::withTrashed()
            ->whereIn('id', AdminAuditLog::query()->select('causer_id')->whereNotNull('causer_id'))
            ->orderBy('name')
            ->get(User::displayNameColumns(['id', 'role', 'deleted_at']));
    }
}
