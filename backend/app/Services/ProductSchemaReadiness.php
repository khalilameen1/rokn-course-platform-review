<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Schema;

final class ProductSchemaReadiness
{
    public const PLAYBACK_COLUMNS = [
        'playback_session_id',
        'playback_session_started_at',
        'last_playback_sequence',
    ];

    public const PROJECT_FOLLOWUP_COLUMNS = [
        'project_followup_message_limit',
        'project_followup_token_budget',
        'project_followup_budget_usd',
        'project_followup_reserve_usd',
    ];

    private const TRAFFIC_TABLES = [
        'users',
        'api_tokens',
        'social_accounts',
        'courses',
        'course_modules',
        'course_sections',
        'lessons',
        'course_enrollments',
        'course_access_plans',
        'orders',
        'wallet_transactions',
        'project_submissions',
        'student_notifications',
        'lesson_media_states',
        'playback_sessions',
        'social_oauth_attempts',
        'store_purchases',
    ];

    private const TRAFFIC_COLUMNS = [
        'users' => ['profile_revision'],
        'api_tokens' => [
            'token', 'user_id', 'issued_at', 'expired_at', 'session_id',
            'device_id', 'platform', 'device_class', 'app_version', 'app_build',
            'auth_provider', 'auth_provider_user_id', 'last_used_at', 'revoked_at',
        ],
        'social_accounts' => ['user_id', 'provider', 'provider_user_id'],
        'social_oauth_attempts' => [
            'state_hash',
            'completion_hash',
            'code_challenge',
            'nonce_hash',
            'encrypted_completion_code',
            'encrypted_session_response',
            'completion_processing_at',
            'completion_claim_id',
        ],
        'packages' => ['is_active', 'direct_enabled'],
        'course_access_plans' => self::PROJECT_FOLLOWUP_COLUMNS,
        'watching_logs' => self::PLAYBACK_COLUMNS,
        'student_section_progress' => ['completed_at'],
    ];

    private const RELEASE_TABLE_FAMILIES = [
        'course access and AI' => [
            'ai_entitlement_usages',
            'ai_usage_events',
            'course_chat_turns',
        ],
        'playback' => ['lesson_watch_evidence'],
        'project delivery' => ['project_feedback_threads', 'project_feedback_messages'],
        'notifications' => [
            'notification_campaigns',
            'notification_campaign_recipients',
            'notification_push_deliveries',
            'user_device_tokens',
        ],
        'wallet and rewards' => ['user_coin_task_attempts', 'reward_rules', 'wallet_credit_lots', 'wallet_debit_allocations'],
        'financial reconciliation' => [
            'financial_entitlement_holds', 'payment_reconciliation_checkpoints',
            'payment_reconciliation_findings', 'financial_anomalies',
        ],
        'WhatsApp linking' => ['user_whatsapp_connections', 'whatsapp_link_tokens'],
        'store billing' => ['store_notification_events'],
        'course checkout' => ['course_checkouts'],
        'discounts' => ['coupon_redemptions'],
        'operations' => [
            'activity_log',
            'product_feature_flags',
            'operational_incidents',
            'bunny_storage_cleanup_candidates',
            'recovery_markers',
        ],
        'support feedback' => ['feedback_reports', 'feedback_attachments', 'support_case_messages', 'support_case_events'],
        'learning continuity' => [
            'saved_folders',
            'saved_folder_lessons',
        ],
        'learner identity artifacts' => ['portfolio_items', 'certificates'],
        'resumable authoring' => [
            'bunny_direct_uploads',
            'course_authoring_revisions',
            'course_authoring_revision_entities',
            'admin_authoring_draft_receipts',
            'admin_authoring_create_intents',
            'profile_update_receipts',
        ],
    ];

    private const RELEASE_COLUMNS = [
        'photos' => ['preview_path'],
        'saved_folders' => ['normalized_name', 'client_request_id'],
        'feedback_reports' => [
            'client_request_id', 'request_fingerprint',
            'requester_email', 'order_id', 'version', 'first_response_due_at',
            'last_user_message_at', 'last_staff_message_at', 'closed_at',
            'reopened_at', 'retention_until', 'resolution_kind',
        ],
        'feedback_attachments' => ['support_case_message_id', 'sha256', 'scan_status'],
        'certificates' => [
            'public_id',
            'holder_name',
            'course_name',
            'certificate_text_template_key',
            'certificate_text',
            'status',
            'verification_level',
            'generation_lease_id',
            'revoked_at',
            'recovery_attempts',
            'recovery_next_attempt_at',
            'recovery_failed_at',
            'recovery_failure_code',
            'artifact_checked_at',
        ],
        'course_access_plans' => [
            'price_egp', 'projects_enabled', 'delivery_cost_usd',
        ],
        'course_enrollments' => [
            'user_id', 'course_id', 'order_id',
            'access_plan_id', 'access_plan_order_id', 'access_plan_snapshot',
            'enrolled_at', 'expires_at', 'is_active', 'access_granted_at',
            'completed_curriculum_revision', 'curriculum_completed_at',
            'completed_with_projects',
        ],
        'ai_usage_events' => ['reservation_expires_at'],
        'wallet_transactions' => [
            'public_id', 'user_id', 'direction', 'category', 'bucket', 'amount',
            'paid_amount', 'reward_amount', 'balance_after',
            'paid_balance_after', 'reward_balance_after',
            'source_type', 'source_id', 'idempotency_key', 'metadata', 'occurred_at',
        ],
        'users' => [
            'wallet_coins', 'wallet_purchased_coins', 'wallet_reward_coins',
        ],
        'settings' => ['reward_coin_piastres', 'reward_discount_percent', 'ai_plan_policy', 'direct_checkout_discount_percent', 'max_course_promotion_percent'],
        'course_checkouts' => [
            'public_id', 'user_id', 'course_id', 'channel', 'status',
            'terms', 'terms_hash', 'package_id', 'funding_order_id',
            'course_order_id', 'authorized_at', 'expires_at', 'completed_at', 'error_code',
        ],
        'orders' => [
            'user_id', 'course_id', 'access_plan_id', 'access_plan_snapshot',
            'parent_order_id', 'purpose', 'package_id', 'package_coins', 'course_code_id',
            'coupon_id', 'coupon_code', 'payment_method', 'payment_method_id',
            'payment_screenshot', 'order_ref', 'checkout_request_key',
            'wallet_transaction_id', 'checkout_expires_at', 'transaction_id',
            'payment_gateway_response', 'amount', 'discount_amount', 'final_amount',
            'gateway_gross_amount', 'gateway_fee_amount', 'gateway_net_amount',
            'gateway_currency', 'gateway_settlement_status', 'gateway_settled_at',
            'total_coins', 'paid_coins', 'reward_coins', 'status', 'financial_status',
            'notes', 'approved_at', 'reversed_at', 'reversal_reason',
            'recovered_coins', 'unrecovered_coins', 'approved_by', 'is_premium_user',
            'created_at', 'updated_at', 'deleted_at',
        ],
        'bills' => [
            'order_id', 'user_id', 'course_id', 'bill_number',
            'amount', 'tax_amount', 'total_amount', 'payment_status',
            'payment_method', 'due_date', 'paid_at', 'notes',
            'created_at', 'updated_at', 'deleted_at',
        ],
        'user_device_tokens' => ['device_os', 'device_id'],
        'courses' => [
            'authoring_version', 'authoring_request_id', 'deleted_at',
            'search_title_normalized', 'search_terms_normalized',
            'certificate_text_template_key',
        ],
        'course_authoring_revisions' => [
            'canonical_course_id', 'revision_course_id',
            'base_authoring_version', 'published_authoring_version',
            'status', 'active_slot', 'clone_key',
        ],
        'course_authoring_revision_entities' => [
            'course_authoring_revision_id', 'entity_type',
            'source_entity_id', 'revision_entity_id',
            'survives_publish', 'carries_learner_state',
            'learner_root_entity_id',
        ],
        'course_ratings' => ['version'],
        'portfolio_items' => ['client_request_id', 'request_fingerprint', 'is_temporary_draft'],
        'portfolio_media' => [
            'client_request_id',
            'content_sha256',
            'mime_type',
            'size_bytes',
            'original_name',
        ],
        'notification_campaigns' => [
            'scheduled_at', 'selection_cursor', 'selection_finished_at',
            'resolved_count', 'skipped_count',
        ],
        'notification_campaign_recipients' => [
            'status', 'attempts', 'claimed_at', 'resolved_at',
        ],
        'notification_push_deliveries' => [
            'status', 'attempts', 'attempted_at', 'accepted_at',
            'failed_at', 'failure_code',
        ],
    ];

    private const RELEASE_UNIQUE_INDEXES = [
        'user_device_tokens' => [
            [['device_id'], 'Push installation ownership is not unique. Run the notification delivery migration before release.'],
        ],
        'course_checkouts' => [
            [['public_id'], 'Course checkout public_id ownership is not unique. Run the checkout migration before release.'],
            [['funding_order_id'], 'Course checkout funding_order_id ownership is not unique. Run the checkout migration before release.'],
            [['course_order_id'], 'Course checkout course_order_id ownership is not unique. Run the checkout migration before release.'],
        ],
        'certificates' => [
            [['user_id', 'course_id'], 'Certificate issuance is not unique per learner and course. Run all certificate migrations before release.'],
            [['public_id'], 'Certificate public verification IDs are not unique. Run all certificate migrations before release.'],
        ],
    ];

    public function cacheKey(bool $launch): string
    {
        $contract = [self::TRAFFIC_TABLES, self::TRAFFIC_COLUMNS];
        if ($launch) {
            $contract = [...$contract, self::RELEASE_TABLE_FAMILIES, self::RELEASE_COLUMNS, self::RELEASE_UNIQUE_INDEXES];
        }

        // Old and new releases may share Redis during a rolling deployment.
        return sprintf(
            'health:%s-schema:%s',
            $launch ? 'launch' : 'critical',
            substr(hash('sha256', json_encode($contract, JSON_THROW_ON_ERROR)), 0, 16)
        );
    }

    public function trafficIsReady(): bool
    {
        foreach (self::TRAFFIC_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        foreach (self::TRAFFIC_COLUMNS as $table => $columns) {
            if (! Schema::hasColumns($table, $columns)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    public function failures(): array
    {
        $failures = [];
        $missingTables = [];
        foreach ((['traffic' => self::TRAFFIC_TABLES] + self::RELEASE_TABLE_FAMILIES) as $family => $tables) {
            $missing = array_values(array_filter(
                $tables,
                static fn (string $table): bool => ! Schema::hasTable($table)
            ));
            if ($missing !== []) {
                $missingTables += array_fill_keys($missing, true);
                $failures[] = sprintf(
                    'The %s schema is incomplete. Missing: %s. Run all forward migrations before release.',
                    $family,
                    implode(', ', $missing)
                );
            }
        }

        foreach (array_merge_recursive(self::TRAFFIC_COLUMNS, self::RELEASE_COLUMNS) as $table => $columns) {
            if (! Schema::hasTable($table)) {
                if (! isset($missingTables[$table])) {
                    $failures[] = "The {$table} schema is incomplete. Missing: {$table}. Run all forward migrations before release.";
                }

                continue;
            }
            $missing = array_diff($columns, array_map('strtolower', Schema::getColumnListing($table)));
            if ($missing !== []) {
                $failures[] = sprintf(
                    'The %s schema is stale. Missing columns: %s. Run all forward migrations before release.',
                    $table,
                    implode(', ', $missing)
                );
            }
        }
        foreach (self::RELEASE_UNIQUE_INDEXES as $table => $indexes) {
            foreach ($indexes as [$columns, $message]) {
                if (Schema::hasTable($table) && Schema::hasColumns($table, $columns) && ! Schema::hasIndex($table, $columns, 'unique')) {
                    $failures[] = $message;
                }
            }
        }

        return $failures;
    }

    /** @return list<string> */
    public function releaseMigrationPaths(Migrator $migrator): array
    {
        $directory = database_path('migrations');

        return self::withRecoveryCopies([...$migrator->paths(), $directory], $directory);
    }

    /** Laravel uses the basename as the migration ledger key on both fresh and upgraded installs. */
    public static function withRecoveryCopies(array $paths, string $directory): array
    {
        $directory = realpath($directory);
        if ($directory === false) {
            return $paths;
        }

        foreach ($paths as $index => $path) {
            $resolved = realpath($path);
            if ($resolved === $directory) {
                $paths[] = $directory.'/recovery';
            } elseif ($resolved !== false && dirname($resolved) === $directory) {
                $recovery = $directory.'/recovery/'.basename($resolved);
                if (is_file($recovery)) {
                    $paths[$index] = $recovery;
                }
            }
        }

        return $paths;
    }

    /** @return array<string, string> Migration IDs keyed to their effective source files. */
    public function releaseMigrationFiles(): array
    {
        $migrator = app('migrator');

        return $migrator->getMigrationFiles($this->releaseMigrationPaths($migrator));
    }

    /** @param array<string, string>|null $plan @return list<string> */
    public function pendingMigrationNames(ConnectionInterface $connection, ?array $plan = null): array
    {
        $table = (string) (config('database.migrations.table') ?? config('database.migrations', 'migrations'));
        $applied = $connection->table($table)->pluck('migration')->all();

        return array_values(array_diff(array_keys($plan ?? $this->releaseMigrationFiles()), $applied));
    }

    /** @param array<string, string>|null $plan */
    public function migrationPlanFingerprint(?array $plan = null): ?string
    {
        $sources = $plan ?? $this->releaseMigrationFiles();
        $recovery = database_path('migrations/recovery');
        $recoveryMigrations = app('migrator')->getMigrationFiles([$recovery]);
        // Recovery scripts can require locked support files outside Laravel's migration filename convention.
        foreach (array_diff(glob($recovery.'/*.php') ?: [], $recoveryMigrations) as $file) {
            $sources['recovery/'.basename($file)] = $file;
        }

        $fingerprint = hash_init('sha256');
        foreach ($sources as $id => $file) {
            $contents = @file_get_contents($file);
            if ($contents === false) {
                return null;
            }

            $normalized = str_replace(["\r\n", "\r"], "\n", $contents);
            hash_update($fingerprint, $id.':'.hash('sha256', $normalized)."\n");
        }

        return hash_final($fingerprint);
    }

    public function matchesMigrationPlanFingerprint(mixed $fingerprint): bool
    {
        if (! is_string($fingerprint)) {
            return false;
        }

        $current = $this->migrationPlanFingerprint();

        return $current !== null && hash_equals($current, $fingerprint);
    }
}
