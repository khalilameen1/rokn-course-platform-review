<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CourseCheckout;
use App\Models\Order;
use App\Services\ArabicSearchNormalizer;
use App\Services\CourseCatalogueRevisionService;
use App\Services\ProductSchemaReadiness;
use App\Services\SavedFolderConsistencyService;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class FinalizeReleaseBackfills extends Command
{
    protected $signature = 'rokn:release-finalize
        {--old-workers-drained : Confirm that the previous release can no longer write}
        {--batch=500 : Rows processed per short transaction}';

    protected $description = 'Close mixed-release backfill gaps after old web and queue processes drain';

    public function handle(
        SavedFolderConsistencyService $savedFolders,
        ArabicSearchNormalizer $searchNormalizer,
        CourseCatalogueRevisionService $catalogueRevisions
    ): int {
        if (! (bool) $this->option('old-workers-drained')) {
            $this->error('Drain the previous web release and queue workers before finalizing backfills.');

            return self::INVALID;
        }

        $batch = filter_var(
            $this->option('batch'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 50, 'max_range' => 2000]]
        );
        if ($batch === false) {
            $this->error('The batch size must be an integer from 50 to 2000.');

            return self::INVALID;
        }

        $result = Cache::lock('release:finalize-backfills:v1', 900)->get(
            fn (): int => $this->finalize($savedFolders, $searchNormalizer, $catalogueRevisions, (int) $batch)
        );
        if ($result === false) {
            $this->error('Another release finalizer is already running.');

            return self::FAILURE;
        }

        return $result;
    }

    private function finalize(
        SavedFolderConsistencyService $savedFolders,
        ArabicSearchNormalizer $searchNormalizer,
        CourseCatalogueRevisionService $catalogueRevisions,
        int $batch
    ): int {
        try {
            if ($this->hasPendingMigrations()) {
                $this->error('Run every forward migration before finalizing overlap backfills.');

                return self::FAILURE;
            }

            $repairedFolders = $savedFolders->repairLegacyFolders((int) $batch);
            // Older workers closed a reversed order before capture but left its checkout pending.
            $reversedCheckouts = CourseCheckout::query()->coursePayments()->where('status', 'pending_payment')
                ->whereIn('course_order_id', Order::query()->select('id')
                    ->whereColumn('orders.user_id', 'course_checkouts.user_id')
                    ->whereColumn('orders.course_id', 'course_checkouts.course_id')
                    ->where('payment_method', Order::PAYMENT_METHOD_KASHIER)
                    ->where('status', Order::STATUS_CANCELLED)->whereNotNull('reversed_at')
                    ->whereIn('financial_status', [Order::FINANCIAL_REFUNDED, Order::FINANCIAL_CHARGEBACK, Order::FINANCIAL_REVERSED]))
                ->update(['status' => 'cancelled', 'error_code' => 'checkout_cancelled']);
            $reindexedCourses = $this->finalizeCourseSearch($searchNormalizer, (int) $batch);
            $remainingFolders = $savedFolders->repairableCount();
            $remainingCourses = $this->staleCourseSearchCount($searchNormalizer, (int) $batch);
            if ($remainingFolders > 0 || $remainingCourses > 0) {
                $this->error(
                    "{$remainingFolders} saved folder(s) and "
                    ."{$remainingCourses} stale course search row(s) remain."
                );

                return self::FAILURE;
            }

            try {
                // A readiness probe may have observed the schema while the
                // rolling migration was incomplete. Both projections derive
                // from the now-final database shape.
                Cache::forget('health:critical-schema:v3');
                Cache::forget('health:launch-schema:v3');
                if ($reindexedCourses > 0) {
                    // Search results are generation-keyed. The backfill writes
                    // with the query builder on purpose, so no Course model
                    // event can rotate that generation for us.
                    $catalogueRevisions->invalidateAfterCommit(function (Throwable $cacheException): void {
                        report($cacheException);
                        $this->warn('Backfills completed; cache projections will refresh on their normal TTL.');
                    });
                }
            } catch (Throwable $cacheException) {
                // The durable backfill is already complete. A Redis outage may
                // delay freshness until the short TTL expires, but must not
                // report the release migration itself as failed and invite an
                // unnecessary replay.
                report($cacheException);
                $this->warn('Backfills completed; cache projections will refresh on their normal TTL.');
            }

            $this->info(
                "Release backfills finalized; {$repairedFolders} saved folder(s) repaired; "
                ."{$reversedCheckouts} reversed checkout(s) closed; "
                ."{$reindexedCourses} course search row(s) refreshed."
            );

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Release finalization stopped safely: '.$exception->getMessage());

            return self::FAILURE;
        }
    }

    private function hasPendingMigrations(): bool
    {
        return app(ProductSchemaReadiness::class)->pendingMigrationNames(DB::connection()) !== [];
    }

    private function finalizeCourseSearch(ArabicSearchNormalizer $normalizer, int $batch): int
    {
        if (! $this->courseSearchSchemaExists()) {
            return 0;
        }

        $updated = 0;
        $this->courseSearchQuery()
            ->chunkById($batch, function ($courses) use ($normalizer, &$updated): void {
                DB::transaction(function () use ($courses, $normalizer, &$updated): void {
                    foreach ($courses as $course) {
                        [$title, $terms] = $normalizer->courseIndex($course);
                        if (
                            hash_equals((string) $course->search_title_normalized, $title)
                            && hash_equals((string) $course->search_terms_normalized, $terms)
                        ) {
                            continue;
                        }

                        $updated += DB::table('courses')
                            ->where('id', $course->id)
                            ->update([
                                'search_title_normalized' => $title,
                                'search_terms_normalized' => $terms,
                            ]);
                    }
                }, 3);
            });

        return $updated;
    }

    private function staleCourseSearchCount(ArabicSearchNormalizer $normalizer, int $batch): int
    {
        if (! $this->courseSearchSchemaExists()) {
            return 0;
        }

        $stale = 0;
        $this->courseSearchQuery()
            ->chunkById($batch, function ($courses) use ($normalizer, &$stale): void {
                foreach ($courses as $course) {
                    [$title, $terms] = $normalizer->courseIndex($course);
                    if (
                        ! hash_equals((string) $course->search_title_normalized, $title)
                        || ! hash_equals((string) $course->search_terms_normalized, $terms)
                    ) {
                        $stale++;
                    }
                }
            });

        return $stale;
    }

    private function courseSearchQuery(): Builder
    {
        return DB::table('courses')
            ->select([
                'id', 'name_ar', 'name_en', 'description_ar', 'description_en',
                'search_keywords_ar', 'search_keywords_en',
                'search_title_normalized', 'search_terms_normalized',
            ])
            ->orderBy('id');
    }

    private function courseSearchSchemaExists(): bool
    {
        return Schema::hasTable('courses')
            && Schema::hasColumns('courses', [
                'name_ar', 'name_en', 'description_ar', 'description_en',
                'search_keywords_ar', 'search_keywords_en',
                'search_title_normalized', 'search_terms_normalized',
            ]);
    }
}
