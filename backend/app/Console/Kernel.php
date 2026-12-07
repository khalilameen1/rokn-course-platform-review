<?php

namespace App\Console;

use App\Jobs\PurgeExpiredApiTokens;
use App\Jobs\SendPostHogJourneys;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        Commands\AuditOrderState::class,
        Commands\CleanupBunnyVideos::class,
        Commands\FinalizePendingProjectSubmissions::class,
    ];

    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('ops:checkpoint-recovery')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        if ((bool) config('operations.disaster_recovery_mode', false)) {
            return;
        }
        $schedule->call(fn () => app(\App\Services\ChatwootSupport::class)->queueDeletedContacts())
            ->name('support:erase-chatwoot-contacts')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);
        if (filled(config('services.posthog.host')) && filled(config('services.posthog.project_token'))) {
            $schedule->job(new SendPostHogJourneys, 'operations')->everyMinute()->onOneServer();
        }
        if ((bool) config('operations.horizon_enabled', false)) {
            $schedule->command('horizon:snapshot')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
        }
        // Keep due maintenance commands sequential. A Flex app instance has a
        // deliberately small memory budget; forking every due command at once
        // can exhaust the whole web container and take the public API down.
        // Each command owns its own overlap/timeout boundary instead.
        $schedule->command('ops:dispatch-queue-heartbeats')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('ops:monitor-runtime')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('orders:audit --limit=5000')
            ->hourly()
            ->withoutOverlapping(15)
            ->onOneServer();
        $schedule->command('payments:reconcile-kashier --limit=100')
            ->everyFifteenMinutes()
            ->withoutOverlapping(20)
            ->onOneServer();
        $schedule->command('projects:finalize-pending')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('ai:release-expired-reservations --limit=500')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        // The chat status poll is a pure read (RFC 9110). Open turns past the
        // worker lease (openrouter.chat_poll_recovery_after_seconds, 10s) are
        // recovered here every five seconds, close to the poll cadence that
        // used to drive recovery. The open-turn query is indexed and empty
        // when no chat is in flight.
        $schedule->command('ai:recover-chat-turns --limit=200')
            ->everyFiveSeconds()
            ->withoutOverlapping(1)
            ->onOneServer();
        $schedule->command('ai:recover-stalled-feedback --limit=200')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('payments:finalize-store-purchases --limit=25')
            ->everyMinute()
            ->withoutOverlapping(30)
            ->onOneServer();
        $schedule->command('courses:resume-checkouts --limit=100')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('ai:reconcile-provider-costs --limit=10')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('outbox:maintain --dispatch=500 --prune=0')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('internal-signals:maintain --limit=500')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('internal-signals:maintain --limit=1 --prune=10000')
            ->dailyAt('02:30')
            ->withoutOverlapping(30)
            ->onOneServer();
        $schedule->command('outbox:maintain --dispatch=0 --prune=5000')
            ->dailyAt('02:20')
            ->withoutOverlapping(30)
            ->onOneServer();
        // Chunked until caught up (5000 rows per chunk). New chunks stop after
        // 10 minutes so the run stays well inside its 30-minute overlap lock
        // and does not hold this scheduler tick for long. Kept daily: a run
        // can reset course-chat context checkpoints and lists media
        // directories, which should not happen hourly.
        $schedule->command('data:prune-operational --limit=5000 --max-seconds=600')
            ->dailyAt('02:40')
            ->withoutOverlapping(30)
            ->onOneServer();
        $schedule->command('playback:maintain --limit=5000')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        // Recheck active references immediately before retiring any remote
        // object. Abandoned direct uploads are approved automatically.
        $schedule->command('bunny:cleanup-videos --limit=100')
            ->everyFifteenMinutes()
            ->withoutOverlapping(30)
            ->onOneServer();
        $schedule->command('bunny:cleanup-storage --limit=100')
            ->everyFifteenMinutes()
            ->withoutOverlapping(30)
            ->onOneServer();
        $schedule->command('bunny:recover-allocations --limit=100')
            ->everyFifteenMinutes()
            ->withoutOverlapping(30)
            ->onOneServer();
        $schedule->command('finance:reconcile-entitlement-anomalies --limit=1000')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        // A queue outage immediately after attaching a draft video must not
        // strand the course in "processing" forever. Unique probe keys make
        // this a no-op while the original job is still alive.
        $schedule->command('media:recover-pending --limit=200 --stale-minutes=2')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        // Read-only provider checks plus operational state updates. Findings
        // are quarantined for review; this command never deletes or unpublishes.
        $schedule->command('media:reconcile --limit=1000')
            ->everyThirtyMinutes()
            ->withoutOverlapping(180)
            ->onOneServer();
        $schedule->job(new PurgeExpiredApiTokens)
            ->dailyAt('01:00')
            ->onOneServer();
        // Reminders open for a whole local hour. Five batches every five
        // minutes keep the former 60 x 500 hourly capacity, while a drained
        // window costs one recipient query per run instead of one per minute.
        $schedule->command('learning:send-nudges --limit=500 --chunks=5')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('notifications:retry-stalled --limit=500')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('notifications:dispatch-scheduled --limit=100')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('notifications:retry-campaigns --limit=50')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('certificates:recover-pending --limit=100')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('operations:prune-rate-limits --days=30')
            ->dailyAt('03:40')
            ->withoutOverlapping(30)
            ->onOneServer();
        $schedule->command('privacy:cleanup-portfolio-media')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('privacy:cleanup-account-files')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
