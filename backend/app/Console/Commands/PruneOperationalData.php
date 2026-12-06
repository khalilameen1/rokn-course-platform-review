<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AiInputAttachment;
use App\Models\PortfolioItem;
use App\Models\User;
use App\Services\BunnyMediaRegistry;
use App\Services\ProjectSubmissionFileRetentionService;
use App\Services\SupportCaseService;
use App\Support\PublicDiskUrl;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;

final class PruneOperationalData extends Command
{
    private const AI_INPUT_OWNER_TABLES = [
        AiInputAttachment::OWNER_COURSE_CHAT_TURN => 'course_chat_turns',
        AiInputAttachment::OWNER_PROJECT_SUBMISSION => 'project_submissions',
        AiInputAttachment::OWNER_PROJECT_FEEDBACK_MESSAGE => 'project_feedback_messages',
    ];

    protected $signature = 'data:prune-operational
        {--limit=5000 : Rows deleted per chunk}
        {--max-seconds=600 : Stop starting new chunks after this many seconds (0 = one chunk per table)}';

    protected $description = 'Bound privacy-sensitive and high-volume operational tables without touching financial ledgers.';

    private float $deadline = 0.0;

    public function handle(BunnyMediaRegistry $mediaRegistry, ProjectSubmissionFileRetentionService $submissionFiles, SupportCaseService $supportCases): int
    {
        $limit = max(100, min(20000, (int) $this->option('limit')));
        $this->deadline = microtime(true) + max(0, (int) $this->option('max-seconds'));
        $counts = [];

        $counts['client_events'] = $this->deleteByIds(
            'client_events',
            fn (Builder $query): Builder => $query->where(
                'received_at',
                '<=',
                now()->subDays(max(1, (int) config('retention.client_events_days', 30)))
            ),
            $limit
        );
        $counts['product_events'] = $this->deleteByIds(
            'product_events',
            fn (Builder $query): Builder => $query->where(
                'received_at',
                '<=',
                now()->subDays(max(1, (int) config('retention.product_events_days', 180)))
            ),
            $limit
        );
        $counts['playback_completed'] = $this->deleteByIds(
            'playback_sessions',
            fn (Builder $query): Builder => $query->whereNotNull('ended_at')->where(
                'ended_at',
                '<=',
                now()->subDays(max(1, (int) config('retention.playback_completed_days', 90)))
            ),
            $limit
        );
        $counts['playback_abandoned'] = $this->deleteByIds(
            'playback_sessions',
            fn (Builder $query): Builder => $query->whereNull('ended_at')->where(
                'started_at',
                '<=',
                now()->subDays(max(1, (int) config('retention.playback_abandoned_days', 30)))
            ),
            $limit
        );
        $counts['playback_metric_rollups'] = $this->deleteByIds(
            'playback_metric_rollups',
            fn (Builder $query): Builder => $query->where(
                'bucket_start',
                '<=',
                now()->subDays(max(30, (int) config('retention.playback_metric_rollups_days', 400)))
            ),
            $limit
        );
        $counts['student_notifications'] = $this->pruneStudentNotifications($limit);
        $counts['support_cases'] = $supportCases->pruneExpired($limit);
        $counts['notification_campaigns'] = $this->deleteByIds(
            'notification_campaigns',
            fn (Builder $query): Builder => $query
                ->whereIn('status', ['completed', 'failed', 'cancelled'])
                ->where(
                    'created_at',
                    '<=',
                    now()->subDays(max(1, (int) config('retention.student_notifications_days', 180)))
                ),
            $limit
        );
        $counts['notification_assets'] = $this->pruneNotificationAssets($limit);
        $counts['social_oauth_attempts'] = $this->deleteByIds(
            'social_oauth_attempts',
            fn (Builder $query): Builder => $query->where(function (Builder $expired): void {
                $expired->where('state_expires_at', '<=', now()->subDay())
                    ->orWhere('completion_expires_at', '<=', now()->subDay());
            }),
            $limit
        );
        $counts['account_deletion_receipts'] = $this->deleteByIds(
            'account_deletion_receipts',
            fn (Builder $query): Builder => $query->where('expires_at', '<=', now()),
            $limit
        );
        $counts['course_chat_turns'] = $this->deleteByIds(
            'course_chat_turns',
            fn (Builder $query): Builder => $query->where('expires_at', '<=', now()),
            $limit
        );
        if (
            $counts['course_chat_turns'] > 0
            && Schema::hasTable('ai_conversation_contexts')
        ) {
            // A checkpoint contains excerpts of its source turns. Rebuild it
            // from the retained rows on the next chat request rather than
            // keeping text whose history row has just crossed retention.
            $counts['course_chat_contexts_reset'] = DB::table('ai_conversation_contexts')
                ->where('scope', 'course_chat')
                ->delete();
        }
        if (Schema::hasTable('ai_conversation_contexts')) {
            $expiredContextIds = DB::table('ai_conversation_contexts')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->limit($limit)
                ->pluck('id');
            $counts['expired_ai_conversation_contexts'] = $expiredContextIds->isEmpty()
                ? 0
                : DB::table('ai_conversation_contexts')
                    ->whereIn('id', $expiredContextIds)
                    ->delete();
        }
        $counts['orphan_ai_inputs'] = $this->pruneAiInputs($limit);
        $counts['project_submission_files'] = $submissionFiles->purgeExpiredTerminalFailures($limit);
        $counts['portfolio_drafts'] = $this->prunePortfolioDrafts($limit, $mediaRegistry);
        $counts['certificate_lease_artifacts'] = $this->pruneCertificateLeaseArtifacts($limit);
        $counts['admin_audit_logs'] = $this->deleteByIds(
            'admin_audit_logs',
            fn (Builder $query): Builder => $query->where(
                'occurred_at',
                '<=',
                now()->subDays(max(30, (int) config('retention.admin_audit_days', 730)))
            ),
            $limit
        );
        $counts['visitors'] = $this->deleteByIds(
            'visitors',
            fn (Builder $query): Builder => $query->where(
                'visited_at',
                '<=',
                now()->subDays(max(1, (int) config('retention.visitors_days', 90)))
            ),
            $limit
        );

        $this->pseudonymizeVisitors($limit);
        $this->info(collect($counts)->map(fn (int $count, string $table): string => "{$table}={$count}")->implode(' '));

        return self::SUCCESS;
    }

    /**
     * Chunked delete loop in the shape of Laravel's MassPrunable::pruneAll():
     * delete one bounded chunk, repeat while chunks come back full. The first
     * chunk always runs; later chunks stop at the run's time budget so one
     * large backlog cannot hold the overlap lock or starve later tables.
     *
     * @param  callable(Builder):Builder  $scope
     */
    private function deleteByIds(string $table, callable $scope, int $limit): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        $deleted = 0;
        do {
            $ids = $scope(DB::table($table))->orderBy('id')->limit($limit)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $deleted += $scope(DB::table($table))->whereIn('id', $ids)->delete();
        } while ($ids->count() === $limit && $this->withinBudget());

        return $deleted;
    }

    private function withinBudget(): bool
    {
        return microtime(true) < $this->deadline;
    }

    private function pseudonymizeVisitors(int $limit): void
    {
        if (! Schema::hasTable('visitors')) {
            return;
        }

        $secret = (string) config('app.key');
        if ($secret === '') {
            return;
        }

        DB::table('visitors')
            ->whereNotNull('ip_address')
            ->whereRaw('LENGTH(ip_address) <> 64')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'ip_address'])
            ->each(function (object $visitor) use ($secret): void {
                DB::table('visitors')->where('id', $visitor->id)->update([
                    'ip_address' => hash_hmac('sha256', (string) $visitor->ip_address, $secret),
                    'user_agent' => null,
                ]);
            });
    }

    private function pruneAiInputs(int $limit): int
    {
        if (! Schema::hasTable('ai_input_attachments')) {
            return 0;
        }
        $candidates = DB::table('ai_input_attachments')
            ->where(function (Builder $query): void {
                $query->where(function (Builder $ready): void {
                    $ready->where('status', AiInputAttachment::READY)
                        ->where('created_at', '<=', now()->subDay());
                })->orWhere(function (Builder $allocating): void {
                    $allocating->where('status', AiInputAttachment::ALLOCATING)
                        ->where('updated_at', '<=', now()->subMinutes(15));
                })->orWhere(function (Builder $stuck): void {
                    $stuck->where('status', AiInputAttachment::DELETING)
                        ->where('updated_at', '<=', now()->subMinutes(15));
                });
            });
        // The batch budget is for cleanup candidates. Live owners can stay
        // in history indefinitely and must not occupy those slots.
        foreach (self::AI_INPUT_OWNER_TABLES as $ownerType => $ownerTable) {
            if (! Schema::hasTable($ownerTable)) {
                $candidates->where(fn (Builder $query): Builder => $query->whereNull('owner_id')
                    ->orWhereNull('owner_type')->orWhere('owner_type', '<>', $ownerType));

                continue;
            }
            $candidates->whereNotExists(fn (Builder $owner): Builder => $owner->selectRaw('1')->from($ownerTable)
                ->where('ai_input_attachments.owner_type', $ownerType)
                ->whereColumn($ownerTable.'.id', 'ai_input_attachments.owner_id'));
        }
        $candidateIds = $candidates->orderBy('id')->limit($limit)->pluck('id');
        $deleted = 0;
        foreach ($candidateIds as $candidateId) {
            try {
                $row = DB::transaction(function () use ($candidateId): ?AiInputAttachment {
                    $candidate = AiInputAttachment::query()->find($candidateId);
                    if (! $candidate) {
                        return null;
                    }
                    // Keep lock ordering aligned with claim/account deletion.
                    User::query()->whereKey($candidate->user_id)->lockForUpdate()->first();
                    $candidate = AiInputAttachment::query()->lockForUpdate()->find($candidateId);
                    if (! $candidate) {
                        return null;
                    }
                    $recovering = $candidate->status === AiInputAttachment::DELETING
                        && $candidate->updated_at?->lte(now()->subMinutes(15));
                    $abandonedAllocation = $candidate->status === AiInputAttachment::ALLOCATING
                        && $candidate->updated_at?->lte(now()->subMinutes(15));
                    if (
                        ! $recovering
                        && ! $abandonedAllocation
                        && (
                            $candidate->status !== AiInputAttachment::READY
                            || $candidate->created_at?->gt(now()->subDay())
                        )
                    ) {
                        return null;
                    }

                    $ownerTable = self::AI_INPUT_OWNER_TABLES[(string) $candidate->owner_type] ?? null;
                    if ($candidate->owner_id !== null && $ownerTable !== null
                        && DB::table($ownerTable)->where('id', $candidate->owner_id)->sharedLock()->first(['id']) !== null) {
                        return null;
                    }
                    $candidate->forceFill(['status' => AiInputAttachment::DELETING])->save();

                    return $candidate->fresh();
                }, 3);
                if (! $row) {
                    continue;
                }

                $otherReference = AiInputAttachment::query()
                    ->where('id', '<>', $row->id)
                    ->where('storage_disk', $row->storage_disk)
                    ->where('storage_path', $row->storage_path)
                    ->exists();
                if (! $otherReference) {
                    $disk = Storage::disk((string) $row->storage_disk);
                    if ($disk->exists((string) $row->storage_path)
                        && ! $disk->delete((string) $row->storage_path)) {
                        continue;
                    }
                }
                $finalized = AiInputAttachment::query()
                    ->whereKey($row->id)
                    ->where('status', AiInputAttachment::DELETING)
                    ->whereNull('owner_id')
                    ->delete();
                if ($finalized === 0 && $row->owner_id !== null) {
                    // Orphaned owners can disappear between the locked recheck
                    // and finalization. They are still safe to delete only if
                    // the owner fields have not changed.
                    $finalized = AiInputAttachment::query()
                        ->whereKey($row->id)
                        ->where('status', AiInputAttachment::DELETING)
                        ->where('owner_type', $row->owner_type)
                        ->where('owner_id', $row->owner_id)
                        ->delete();
                }
                $deleted += $finalized;
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return $deleted;
    }

    private function prunePortfolioDrafts(int $limit, BunnyMediaRegistry $mediaRegistry): int
    {
        if (! Schema::hasColumn('portfolio_items', 'is_temporary_draft')) {
            return 0;
        }

        $staleBefore = now()->subDays(max(1, (int) config('retention.portfolio_drafts_days', 30)));
        $ids = PortfolioItem::query()
            ->where('is_temporary_draft', true)
            ->whereNull('deletion_started_at')
            ->where('updated_at', '<=', $staleBefore)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');
        $deleted = 0;
        foreach ($ids as $id) {
            $deleted += DB::transaction(function () use ($id, $mediaRegistry, $staleBefore): int {
                $observed = PortfolioItem::query()->find($id);
                if (! $observed) {
                    return 0;
                }
                $user = User::query()->whereKey($observed->user_id)->lockForUpdate()->first();
                if (! $user) {
                    return 0;
                }
                $item = $user->portfolioItems()->lockForUpdate()->find($id);
                if (
                    ! $item
                    || ! $item->is_temporary_draft
                    || $item->deletion_started_at
                    || $item->updated_at?->isAfter($staleBefore)
                ) {
                    return 0;
                }
                $mediaRegistry->retainUnresolvedPortfolioAllocations((int) $user->id, (int) $item->id);
                $item->forceFill(['deletion_started_at' => now()])->save();
                foreach ($item->mediaFiles()->lockForUpdate()->get() as $media) {
                    if ($media->file_type === 'video' && $media->file_path) {
                        $candidate = $mediaRegistry->queueVideoCleanup(
                            $media->file_path,
                            null,
                            'portfolio_draft_abandoned',
                            1,
                            false
                        );
                        if (! $candidate) {
                            throw new \RuntimeException('Unable to persist draft video cleanup.');
                        }
                    } elseif ($media->file_type === 'image' && $media->file_path) {
                        if (! $mediaRegistry->queueStorageCleanup(
                            $media->file_path,
                            'portfolio_draft_abandoned'
                        )) {
                            throw new \RuntimeException('Unable to persist draft image cleanup.');
                        }
                    }
                    $media->delete();
                }
                $item->delete();

                return 1;
            }, 3);
        }

        return $deleted;
    }

    private function pruneCertificateLeaseArtifacts(int $limit): int
    {
        if (! Schema::hasTable('certificates') || ! Schema::hasColumn('certificates', 'image_path')) {
            return 0;
        }
        $disk = Storage::disk((string) config('certificate.disk', 'public'));
        $cutoff = now()->subDay()->timestamp;

        return $this->pruneListedFiles($disk, 'certificates', $limit, static function (FileAttributes $file) use ($disk, $cutoff): bool {
            $path = $file->path();

            return preg_match('#^certificates/certificate_[a-f0-9-]{36}_[a-f0-9]{32}\.png$#i', $path) === 1
                && ($file->lastModified() ?? $disk->lastModified($path)) <= $cutoff
                && ! DB::table('certificates')->where('image_path', $path)->exists();
        });
    }

    private function pruneStudentNotifications(int $limit): int
    {
        if (! Schema::hasTable('student_notifications')) {
            return 0;
        }

        $columns = Schema::hasColumn('student_notifications', 'image_url')
            ? ['id', 'image_url']
            : ['id'];
        $deleted = 0;
        do {
            $rows = DB::table('student_notifications')
                ->where(
                    'created_at',
                    '<=',
                    now()->subDays(max(1, (int) config('retention.student_notifications_days', 180)))
                )
                ->orderBy('id')
                ->limit($limit)
                ->get($columns);
            if ($rows->isEmpty()) {
                break;
            }

            $deleted += DB::table('student_notifications')
                ->whereIn('id', $rows->pluck('id'))
                ->delete();
            if ($columns !== ['id']) {
                $this->deleteUnreferencedNotificationImages($rows->pluck('image_url'));
            }
        } while ($rows->count() === $limit && $this->withinBudget());

        return $deleted;
    }

    /** @param Collection<int, mixed> $imageUrls */
    private function deleteUnreferencedNotificationImages(Collection $imageUrls): void
    {
        $imageUrls = $imageUrls->filter()->unique();
        if ($imageUrls->isEmpty()) {
            return;
        }

        // Rebuilt after each chunk's delete, exactly as before, so a file
        // still referenced by a retained row or campaign is never removed.
        $referencedAssets = $this->notificationAssetReferenceSet();
        $imageUrls->each(function (string $url) use ($referencedAssets): void {
            $path = PublicDiskUrl::pathFrom($url);
            if (
                is_string($path)
                && str_starts_with($path, 'student-notifications/')
                && ! isset($referencedAssets[$path])
            ) {
                Storage::disk('public')->delete($path);
            }
        });
    }

    private function pruneNotificationAssets(int $limit): int
    {
        if (
            ! Schema::hasTable('student_notifications')
            || ! Schema::hasColumn('student_notifications', 'image_url')
        ) {
            return 0;
        }

        $disk = Storage::disk('public');
        $referencedAssets = $this->notificationAssetReferenceSet();
        $cutoff = now()->subDay()->timestamp;

        return $this->pruneListedFiles($disk, 'student-notifications', $limit, static function (FileAttributes $file) use ($disk, $referencedAssets, $cutoff): bool {
            $path = $file->path();

            return ! isset($referencedAssets[$path])
                && ($file->lastModified() ?? $disk->lastModified($path)) <= $cutoff;
        });
    }

    /** @param Closure(FileAttributes): bool $canDelete */
    private function pruneListedFiles(FilesystemAdapter $disk, string $directory, int $limit, Closure $canDelete): int
    {
        $deleted = 0;
        foreach ($disk->getDriver()->listContents($directory, false) as $entry) {
            if (! $entry instanceof FileAttributes || ! $canDelete($entry)) {
                continue;
            }

            if ($disk->delete($entry->path())) {
                $deleted++;
            }
            if (--$limit === 0) {
                break;
            }
        }

        return $deleted;
    }

    /** @return array<string,true> */
    private function notificationAssetReferenceSet(): array
    {
        $paths = [];
        foreach (['student_notifications', 'notification_campaigns'] as $table) {
            if (
                ! Schema::hasTable($table)
                || ! Schema::hasColumns($table, ['id', 'image_url'])
            ) {
                continue;
            }

            DB::table($table)
                ->select(['id', 'image_url'])
                ->whereNotNull('image_url')
                ->where('image_url', 'like', '%student-notifications%')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use (&$paths): void {
                    foreach ($rows as $row) {
                        $path = PublicDiskUrl::pathFrom((string) $row->image_url);
                        if (
                            is_string($path)
                            && str_starts_with($path, 'student-notifications/')
                        ) {
                            $paths[$path] = true;
                        }
                    }
                });
        }

        return $paths;
    }
}
