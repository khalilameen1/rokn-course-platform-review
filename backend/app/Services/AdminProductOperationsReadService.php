<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use App\Models\ClientEvent;
use App\Models\CoinEarningMethod;
use App\Models\Course;
use App\Models\CourseCode;
use App\Models\CourseGrantClaim;
use App\Models\FinancialAnomaly;
use App\Models\OperationalIncident;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlaybackSession;
use App\Models\PortfolioItem;
use App\Models\ProjectSubmission;
use App\Models\Setting;
use App\Models\StoreNotificationEvent;
use App\Models\StudentNotification;
use App\Support\AdminStudentSearch;
use App\Support\BusinessClock;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;

/** Read-only dashboard composition. Recovery commands are never executed by this report. */
final class AdminProductOperationsReadService
{
    public function __construct(
        private readonly AdminContentInventoryReadService $inventory,
        private readonly LessonMediaReadinessReport $lessonMedia,
        private readonly ProductionCapabilityService $capabilities,
        private readonly AppReleasePolicyService $releasePolicy,
        private readonly CourseCatalogueQueryService $catalogue,
        private readonly PlaybackOperationsService $playbackOperationsService,
        private readonly OperationsReadinessService $operationsReadiness,
        private readonly ProductFeatureFlagService $productFeatureFlags,
        private readonly PaymentChannelReportService $paymentChannels,
        private readonly CourseFinancialLedgerReportService $financialLedger,
        private readonly ProviderOperationalEvidenceService $providerEvidenceService,
        private readonly OperationalRuntimeService $operationalRuntime,
    ) {}

    /** @return LengthAwarePaginator<int, Course> */
    public function coursePage(?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $query = $this->inventory->courses();
        if (filled($search)) {
            $names = $query->getConnection() instanceof SQLiteConnection
                ? "COALESCE(name_ar, '') || ' ' || COALESCE(name_en, '')"
                : "CONCAT(COALESCE(name_ar, ''), ' ', COALESCE(name_en, ''))";
            $query->whereRaw("({$names}) LIKE ? ESCAPE '!'", ['%'.AdminStudentSearch::escape($search).'%']);
        }
        $courses = $query
            ->withCount([
                'sections',
                'modules',
                'activeEnrollments',
                'ratings',
                'accessPlans as ai_plans_count' => fn ($query) => $query
                    ->where(function ($plans): void {
                        $plans->where('chat_enabled', true)
                            ->orWhereIn('project_feedback_level', ['report', 'enhanced']);
                    }),
            ])
            ->withAvg('ratings', 'rating')
            ->orderByDesc('is_main_course')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
        $courseCoinSummaries = $this->financialLedger->courseSummaries($courses->getCollection()->pluck('id'));
        $courses->getCollection()->each(function (Course $course) use ($courseCoinSummaries): void {
            $summary = $courseCoinSummaries->get((int) $course->id, []);
            $course->setAttribute('total_coins_spent', (int) ($summary['total_coins'] ?? 0));
            $course->setAttribute('paid_coins_spent', (int) ($summary['paid_coins'] ?? 0));
            $course->setAttribute('reward_coins_spent', (int) ($summary['reward_coins'] ?? 0));
            $course->setAttribute(
                'coin_ledger_incomplete_orders',
                (int) ($summary['incomplete_orders'] ?? 0)
            );
        });

        return $courses;
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        [$todayStart, $todayEnd] = BusinessClock::localDayRangeUtc(
            BusinessClock::now()->format('Y-m-d')
        );
        $settings = Setting::query()->first() ?? new Setting;
        $capabilityReport = $this->capabilities->report();
        $mobileRelease = $this->releasePolicy->launchReadiness();
        $missingReleaseChannels = collect($mobileRelease['required_channels'] ?? [])
            ->reject(fn (string $channel): bool => (bool) data_get($mobileRelease, "channels.{$channel}.ready"))
            ->map(fn (string $channel): string => match ($channel) {
                AppReleasePolicyService::CHANNEL_DIRECT => 'نسخة APK المباشرة',
                AppReleasePolicyService::CHANNEL_PLAY => 'نسخة Google Play',
                AppReleasePolicyService::CHANNEL_APP_STORE => 'نسخة App Store',
                default => $channel,
            })
            ->values();
        $mobileReleaseCapability = [
            'ready' => (bool) ($mobileRelease['ready'] ?? false),
            'reason' => (bool) ($mobileRelease['ready'] ?? false)
                ? 'توجد نسخة فعالة لكل قناة إصدار معلنة'
                : ($missingReleaseChannels->isEmpty()
                    ? 'لا توجد قناة إصدار معلنة'
                    : 'لا توجد نسخة فعالة وصالحة: '.$missingReleaseChannels->implode(' و')),
        ];
        $readiness = [
            'hero' => $this->inventory->courses()->where('is_main_course', true)->count() === 1,
            // Measure the public boundary itself. A published database row can
            // still be hidden or malformed and therefore absent from the app.
            'published_course' => $this->catalogue->constrainPublic(Course::query())->exists(),
            'auth_methods' => (bool) data_get($capabilityReport, 'capabilities.social.ready'),
            'packages' => Package::query()->where('price', '>', 0)->where('coins', '>', 0)->exists(),
            'reward_tasks' => CoinEarningMethod::query()->active()->exists(),
            'support' => filled($settings->support_whatsapp_url),
            'external_monitoring' => filled(config('sentry.dsn'))
                && (bool) config('nightwatch.enabled')
                && filled(config('nightwatch.token')),
        ];

        $grantUpgradeOrders = Order::query()
            ->financiallyEffective()
            ->where(function ($upgrades): void {
                $upgrades->where('notes', 'like', 'Full-track upgrade from grant order #%')
                    ->orWhereHas('parentOrder.courseCode', function ($codes): void {
                        $codes->where('is_grant', true)
                            ->orWhereNotNull('allowed_email_domains');
                    });
            })
            ->get();
        $grantUpgradeAllocations = $this->financialLedger->allocationsForOrders(
            $grantUpgradeOrders
        );

        $media = $this->lessonMedia->snapshot();
        $mediaAttention = $media['lessons'];

        $issuedCertificates = Certificate::query()
            ->where(function ($query): void {
                $query->whereNull('status')->orWhere('status', 'active');
            })
            ->whereNull('revoked_at')
            ->whereNotNull('image_path')
            ->where('image_path', '<>', '')
            ->where('image_path', '<>', 'pending');
        $pendingCertificates = Certificate::query()
            ->where(function ($query): void {
                $query->whereNull('status')->orWhere('status', 'active');
            })
            ->whereNull('revoked_at')
            ->where('image_path', 'pending');
        $revokedCertificates = Certificate::query()
            ->where(function ($query): void {
                $query->where('status', 'revoked')->orWhereNotNull('revoked_at');
            });

        $catalogueCounts = $this->inventory->courses()->toBase()
            ->selectRaw('COUNT(*) AS courses')
            ->selectRaw('COUNT(CASE WHEN is_coming_soon = 0 THEN 1 END) AS published')
            ->selectRaw('COUNT(CASE WHEN is_coming_soon = 1 AND is_catalog_visible = 1 THEN 1 END) AS coming_soon')
            ->first();
        $counts = [
            'courses' => (int) $catalogueCounts->courses,
            'published' => (int) $catalogueCounts->published,
            'coming_soon' => (int) $catalogueCounts->coming_soon,
            'packages' => Package::query()->count(),
            'reward_tasks' => CoinEarningMethod::query()->active()->count(),
            'grants' => CourseCode::query()
                ->where(function ($query): void {
                    $query->where('is_grant', true)
                        ->orWhereNotNull('allowed_email_domains');
                })
                ->count(),
            'grant_claims' => CourseGrantClaim::query()->count(),
            'grant_upgrades' => $grantUpgradeOrders->count(),
            'pending_projects' => ProjectSubmission::query()->where('review_status', ProjectSubmission::STATUS_PENDING)->count(),
            'certificates' => $issuedCertificates->count(),
            'certificates_pending' => $pendingCertificates->count(),
            'certificates_revoked' => $revokedCertificates->count(),
            'portfolio_items' => PortfolioItem::query()->count(),
            'notifications' => StudentNotification::query()->count(),
            'media_ready' => $media['ready'],
            'media_attention' => $media['attention'],
            'playback_sessions_today' => PlaybackSession::query()
                ->where('started_at', '>=', $todayStart)
                ->where('started_at', '<', $todayEnd)
                ->count(),
            'financial_anomalies' => Schema::hasTable('financial_anomalies')
                ? FinancialAnomaly::query()->where('status', FinancialAnomaly::STATUS_OPEN)->count()
                : 0,
            'store_notification_reviews' => Schema::hasTable('store_notification_events')
                ? StoreNotificationEvent::query()
                    ->where('status', StoreNotificationEvent::STATUS_REVIEW_REQUIRED)
                    ->count()
                : 0,
        ];

        $financialAnomalies = Schema::hasTable('financial_anomalies')
            ? FinancialAnomaly::query()
                ->with([
                    'user:id,name,email',
                    'course:id,name_ar,name_en',
                    'order:id,order_ref',
                ])
                ->where('status', FinancialAnomaly::STATUS_OPEN)
                ->latest('detected_at')
                ->limit(20)
                ->get()
            : collect();

        $storeNotificationReviews = Schema::hasTable('store_notification_events')
            ? StoreNotificationEvent::query()
                ->where('status', StoreNotificationEvent::STATUS_REVIEW_REQUIRED)
                ->latest('received_at')
                ->limit(20)
                ->get()
            : collect();

        $paymentChannelReport = $this->paymentChannels->summary();
        $courseTotals = $this->financialLedger->activeCourseTotals();
        $finance = [
            'cash_revenue' => (float) $paymentChannelReport['egp']['confirmed_gross_amount'],
            'cash_revenue_catalog_estimate' => (float) $paymentChannelReport['egp']['catalog_estimated_gross_amount'],
            'confirmed_net_revenue' => (float) $paymentChannelReport['egp']['confirmed_net_amount'],
            'estimated_net_revenue' => (float) $paymentChannelReport['egp']['estimated_net_amount'],
            'pending_settlements' => (int) $paymentChannelReport['egp']['pending_settlement_count'],
            'course_coins' => $courseTotals['total_coins'],
            'course_paid_coins' => $courseTotals['paid_coins'],
            'course_reward_coins' => $courseTotals['reward_coins'],
            'course_ledger_incomplete_orders' => $courseTotals['incomplete_orders'],
            'refunds' => Order::query()->whereIn('financial_status', [
                Order::FINANCIAL_REFUNDED,
                Order::FINANCIAL_CHARGEBACK,
                Order::FINANCIAL_REVERSED,
                Order::FINANCIAL_PARTIALLY_RECOVERED,
                Order::FINANCIAL_REVIEW_REQUIRED,
            ])->count(),
            'grant_upgrade_paid_coins' => (int) $grantUpgradeAllocations->sum('paid_coins'),
            'grant_upgrade_reward_coins' => (int) $grantUpgradeAllocations->sum('reward_coins'),
        ];

        $playbackOperations = $this->playbackOperationsService->snapshot(12);
        $mediaReconcileStatus = $this->operationsReadiness->mediaReconcileStatus();
        $backupReadiness = $this->operationsReadiness->backupReadiness();
        $featureFlags = $this->productFeatureFlags->operationalSnapshot();
        $providerEvidence = $this->providerEvidenceService->report();
        $runtime = $this->operationalRuntime->snapshot();
        $runtimeHeartbeatFailures = collect(data_get($runtime, 'queues', []))
            ->filter(fn (array $queue): bool => ! (bool) ($queue['healthy'] ?? false))
            ->keys()
            ->values();
        if (! (bool) data_get($runtime, 'scheduler.healthy')) {
            $runtimeHeartbeatFailures->prepend('scheduler');
        }
        $launchReady = (bool) data_get($capabilityReport, 'ready')
            && (bool) ($mobileRelease['ready'] ?? false)
            && $readiness['external_monitoring'];
        $operationalIncidents = Schema::hasTable('operational_incidents')
            ? OperationalIncident::query()
                ->where('status', OperationalIncident::STATUS_OPEN)
                ->orderByRaw("CASE WHEN severity = 'critical' THEN 0 ELSE 1 END")
                ->orderBy('first_seen_at')
                ->limit(50)
                ->get()
            : collect();
        $recentClientFailures = Schema::hasTable('client_events')
            ? ClientEvent::query()
                ->with('user:id,name,email')
                ->whereIn('severity', ['error', 'fatal'])
                ->latest('occurred_at')
                ->limit(20)
                ->get()
            : collect();
        $clientFailuresLastDay = Schema::hasTable('client_events')
            ? ClientEvent::query()
                ->whereIn('severity', ['error', 'fatal'])
                ->where('occurred_at', '>=', now()->subDay())
                ->count()
            : 0;

        return compact(
            'settings', 'readiness', 'counts', 'finance', 'capabilityReport', 'mediaAttention',
            'playbackOperations', 'mediaReconcileStatus', 'backupReadiness', 'featureFlags',
            'financialAnomalies', 'paymentChannelReport', 'storeNotificationReviews', 'providerEvidence',
            'runtime', 'operationalIncidents', 'runtimeHeartbeatFailures', 'launchReady',
            'mobileReleaseCapability', 'recentClientFailures', 'clientFailuresLastDay'
        );
    }
}
