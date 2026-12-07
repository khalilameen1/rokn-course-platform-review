<?php

declare(strict_types=1);

namespace App\Services;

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

    /** @return list<string> */
    public function failures(): array
    {
        $families = [
            'social sign-in' => ['api_tokens', 'social_accounts', 'social_oauth_attempts'],
            'course access and AI' => [
                'course_access_plans',
                'ai_entitlement_usages',
                'ai_usage_events',
                'course_chat_turns',
            ],
            'playback' => ['lesson_media_states', 'playback_sessions', 'lesson_watch_evidence'],
            'project delivery' => ['project_submissions', 'project_feedback_threads', 'project_feedback_messages'],
            'notifications' => [
                'student_notifications',
                'notification_campaigns',
                'notification_campaign_recipients',
                'notification_push_deliveries',
                'user_device_tokens',
            ],
            'wallet and rewards' => ['wallet_transactions', 'user_coin_task_attempts', 'reward_rules'],
            'WhatsApp linking' => ['user_whatsapp_connections', 'whatsapp_link_tokens'],
            'store billing' => ['store_purchases', 'store_notification_events'],
            'course checkout' => ['course_checkouts'],
            'discounts' => ['coupon_redemptions'],
            'operations' => [
                'admin_audit_logs',
                'product_feature_flags',
                'operational_incidents',
                'bunny_storage_cleanup_candidates',
                'recovery_markers',
            ],
            'support feedback' => ['feedback_reports', 'feedback_attachments', 'support_case_messages', 'support_case_events'],
            'learning continuity' => [
                'student_section_progress',
                'watching_logs',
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

        $failures = [];
        foreach ($families as $family => $tables) {
            $missing = array_values(array_filter(
                $tables,
                static fn (string $table): bool => ! Schema::hasTable($table)
            ));
            if ($missing !== []) {
                $failures[] = sprintf(
                    'The %s schema is incomplete. Missing: %s. Run all forward migrations before release.',
                    $family,
                    implode(', ', $missing)
                );
            }
        }

        $requiredColumns = [
            'photos' => ['preview_path'],
            'student_section_progress' => ['completed_at'],
            'watching_logs' => self::PLAYBACK_COLUMNS,
            'saved_folders' => ['normalized_name', 'client_request_id'],
            'feedback_reports' => [
                'client_request_id', 'request_fingerprint', 'guest_access_hash',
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
                ...self::PROJECT_FOLLOWUP_COLUMNS,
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
                'profile_revision',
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
            'api_tokens' => [
                'session_id', 'device_id', 'platform', 'device_class', 'app_version',
                'app_build', 'auth_provider', 'auth_provider_user_id',
                'last_used_at', 'revoked_at',
            ],
            'user_device_tokens' => ['device_os', 'device_id'],
            'packages' => ['is_active', 'direct_enabled'],
            'courses' => [
                'authoring_version', 'authoring_request_id', 'deleted_at',
                'search_title_normalized', 'search_terms_normalized',
                'attachment_prompt_frequency', 'certificate_text_template_key',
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
            'social_oauth_attempts' => [
                'code_challenge', 'nonce_hash', 'completion_processing_at',
                'completion_claim_id', 'encrypted_completion_code',
                'encrypted_session_response',
            ],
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
        foreach ($requiredColumns as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $missing = array_values(array_filter(
                $columns,
                static fn (string $column): bool => ! Schema::hasColumn($table, $column)
            ));
            if ($missing !== []) {
                $failures[] = sprintf(
                    'The %s schema is stale. Missing columns: %s. Run all forward migrations before release.',
                    $table,
                    implode(', ', $missing)
                );
            }
        }
        if (Schema::hasTable('user_device_tokens')
            && Schema::hasColumn('user_device_tokens', 'device_id')
            && ! Schema::hasIndex('user_device_tokens', ['device_id'], 'unique')) {
            $failures[] = 'Push installation ownership is not unique. Run the notification delivery migration before release.';
        }
        if (Schema::hasTable('course_checkouts')) {
            foreach (['public_id', 'funding_order_id', 'course_order_id'] as $column) {
                if (! Schema::hasIndex('course_checkouts', [$column], 'unique')) {
                    $failures[] = "Course checkout {$column} ownership is not unique. Run the checkout migration before release.";
                }
            }
        }
        if (Schema::hasTable('certificates')
            && Schema::hasColumns('certificates', ['user_id', 'course_id'])
            && ! Schema::hasIndex('certificates', ['user_id', 'course_id'], 'unique')) {
            $failures[] = 'Certificate issuance is not unique per learner and course. Run all certificate migrations before release.';
        }
        if (Schema::hasTable('certificates')
            && Schema::hasColumn('certificates', 'public_id')
            && ! Schema::hasIndex('certificates', ['public_id'], 'unique')) {
            $failures[] = 'Certificate public verification IDs are not unique. Run all certificate migrations before release.';
        }

        return $failures;
    }
}
