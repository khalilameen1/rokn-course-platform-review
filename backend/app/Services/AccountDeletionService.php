<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\StudentIdentityBroker;
use App\Models\AccountFileDeletion;
use App\Models\CourseEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class AccountDeletionService
{
    public function __construct(
        private readonly AcquisitionRewardTombstoneService $rewardTombstones,
        private readonly AccountAiDataErasureService $aiData,
        private readonly AccountPortfolioErasureService $portfolioData,
        private readonly AccountUploadedContentErasureService $uploadedContent,
        private readonly StoredFileDeletionService $files,
        private readonly SocialIdentityGuardService $identityGuards,
        private readonly AppleService $apple,
        private readonly CourseCatalogueRevisionService $catalogueRevisions,
        private readonly AccountDeletionReceiptService $receipts
    ) {}

    /**
     * Remove account identity while retaining the relational shell required by
     * payment, wallet and enrolment records.
     *
     * @return array{local_cleanup_pending: bool, remote_portfolio_cleanup_pending: bool}
     */
    public function delete(User $user, #[\SensitiveParameter] ?string $receiptBearer = null, ?string $deviceKey = null): array
    {
        // Mark every currently linked provider before taking the user lock.
        // A provider callback already in flight can then be rejected without
        // deadlocking against the account aggregate deletion transaction.
        $this->identityGuards->markDeletionStarted((int) $user->id);
        $remotePortfolioCleanupPending = false;
        $cleanupOutboxIds = [];

        DB::transaction(function () use (
            $user,
            $receiptBearer,
            $deviceKey,
            &$remotePortfolioCleanupPending,
            &$cleanupOutboxIds
        ): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            // Cover a provider linked in the narrow interval between the first
            // identity snapshot and this aggregate lock.
            $this->identityGuards->markDeletionStarted((int) $locked->id);
            app(StudentIdentityBroker::class)->deleteFor($locked);
            $this->apple->revokeForAccountDeletion($locked);
            $userId = (int) $locked->id;
            $catalogueEnrollmentCountChanged = strtolower((string) $locked->role) === 'client'
                && CourseEnrollment::query()
                    ->where('user_id', $userId)
                    ->active()
                    ->exists();
            $originalPhone = trim((string) $locked->getRawOriginal('phone'));
            $storedFiles = $this->uploadedContent->eraseLearningFilesWithinDeletion($locked);

            $remotePortfolioCleanupPending = $this->portfolioData->eraseWithinDeletion($userId);

            $storedFiles = array_merge(
                $storedFiles,
                $this->uploadedContent->eraseSupportFilesWithinDeletion($userId)
            );

            $this->aiData->eraseWithinDeletion($userId);
            // Aggregate playback timings remain useful for media health;
            // host/device diagnostics are not part of the learning record.
            DB::table('playback_sessions')->where('user_id', $userId)->update(
                [
                    'source_host' => null,
                    'diagnostics' => null,
                    'last_error_code' => null,
                    'updated_at' => now(),
                ]
            );
            // Retain anonymous funnel totals without a device/session join key.
            DB::table('product_events')->where('user_id', $userId)->update(
                [
                    'user_id' => null,
                    'actor_key' => null,
                    'session_key' => null,
                ]
            );
            DB::table('client_events')->where('user_id', $userId)->update(['user_id' => null]);
            DB::table('attendances')->where('user_id', $userId)->update([
                'notes' => null,
                'updated_at' => now(),
            ]);
            // Explicit deletion is required because users are soft-deleted;
            // the database cascade would otherwise never run.
            DB::table('project_feedback_threads')->where('user_id', $userId)->delete();
            DB::table('course_chat_turns')->where('user_id', $userId)->delete();

            $storedFiles = array_merge(
                $storedFiles,
                $this->uploadedContent->eraseLegacyPhotosWithinDeletion($userId)
            );

            // Keep one-time acquisition rewards one-time even if the learner
            // later signs up again with the same provider identity. The
            // tombstone contains only a keyed HMAC and consumed reward keys;
            // this must happen before social_accounts is erased.
            $this->rewardTombstones->rememberConsumedRewards($locked);

            $this->deleteByUserId('user_device_tokens', $userId);
            $this->deleteByUserId('social_accounts', $userId);
            $this->deleteByUserId('sessions', $userId);
            $this->deleteByUserId('watching_logs', $userId);
            // Keep the fingerprint that prevents a second grant while erasing
            // the email fragment stored by older redemptions.
            DB::table('course_grant_claims')->where('user_id', $userId)
                ->whereNotNull('email_hint')->update(['email_hint' => null]);
            // Academic evidence is deliberately not part of "clear watch
            // history", but full account deletion must remove it as personal
            // learning data.
            $this->deleteByUserId('lesson_watch_evidence', $userId);
            $this->deleteByUserId('login_logs', $userId);
            $this->deleteByUserId('payment_infos', $userId);
            // These are user-controlled or communication records, not the
            // financial/learning evidence retained for legal disputes.
            $this->deleteByUserId('saved_folders', $userId);
            $this->deleteByUserId('profile_update_receipts', $userId);
            $this->deleteByUserId('classification_user', $userId);
            $this->deleteByUserId('portfolio_video_uploads', $userId);
            $this->deleteByUserId('ai_conversation_contexts', $userId);
            $this->deleteByUserId('student_notifications', $userId);
            $this->deleteByUserId('user_notes', $userId);
            // Query-builder deletion is intentional during account
            // erasure, but it bypasses CourseRating model events.
            $courseRatingsDeleted = DB::table('course_ratings')
                ->where('user_id', $userId)
                ->delete() > 0;
            $this->deleteByUserId('store_user', $userId);
            $this->deleteByUserId('whatsapp_link_tokens', $userId);
            $this->deleteByUserId('user_whatsapp_connections', $userId);

            $tokenTable = (string) config('multiple-tokens-auth.table', 'api_tokens');
            $this->deleteByUserId($tokenTable, $userId);

            if ($originalPhone !== '') {
                DB::table('verification_codes')->where('phone', $originalPhone)->delete();
            }

            $suffix = $userId.'-'.Str::lower(Str::random(12));
            $anonymized = [
                'name' => 'حساب محذوف',
                'name_ar' => null,
                'name_en' => null,
                'email' => $this->receipts->recoveryAddress($receiptBearer, $deviceKey) ?? 'deleted-'.$suffix.'@deleted.rokn.local',
                'email_verified_at' => null,
                'phone' => 'deleted-'.$suffix,
                'phone_verified_at' => null,
                'password' => Hash::make(Str::random(64)),
                'ai_consent_version' => null,
                'ai_consent_accepted_at' => null,
                'api_token' => null,
                'access_token' => null,
                'remember_token' => null,
                'device_os' => null,
                'locked_device_id' => null,
                'active' => false,
                'is_online' => false,
                'provider_request' => false,
                'notifications_status' => false,
                'watch_history_enabled' => false,
                'marketing_notifications_enabled' => false,
                'profile_image' => null,
                'job_title' => null,
                'bio' => null,
                'bio_ar' => null,
                'bio_en' => null,
                'birthday' => null,
                'gender' => 'other',
                'first_name' => null,
                'second_name' => null,
                'last_name' => null,
                'parent_phone' => null,
                'parent_job' => null,
                'type' => null,
                'governorate' => null,
                'car_model' => null,
                'car_year' => null,
                'bank_account_name' => null,
                'bank_account_id' => null,
                'portfolio_slug' => null,
                'portfolio_headline' => null,
                'portfolio_location' => null,
                'portfolio_skills' => null,
                'portfolio_links' => null,
            ];

            $cleanupOutboxIds = $this->files->queueReleasedFiles($storedFiles, $userId);

            $locked->forceFill($anonymized)->save();
            // The legacy HasPhoto deleting hook performs immediate filesystem
            // I/O. It has already been replaced above with transactional,
            // retriable outbox work, so suppress that hook here.
            $locked->deleteQuietly();
            if ($receiptBearer !== null) {
                $this->receipts->recordWithinDeletion($receiptBearer);
            }

            if ($courseRatingsDeleted || $catalogueEnrollmentCountChanged) {
                // A verified support request may own an outer transaction.
                // Invalidate only after that whole workflow (including its
                // audit record) commits; discard this callback on rollback.
                $this->catalogueRevisions->invalidateAfterCommit();
            }
        });

        $cleanupPending = AccountFileDeletion::query()
            ->whereIn('id', $cleanupOutboxIds)
            ->whereNotIn('status', [
                AccountFileDeletion::STATUS_COMPLETED,
                AccountFileDeletion::STATUS_SKIPPED,
            ])
            ->exists();

        return [
            'local_cleanup_pending' => $cleanupPending,
            'remote_portfolio_cleanup_pending' => $remotePortfolioCleanupPending,
        ];
    }

    private function deleteByUserId(string $table, int $userId): void
    {
        DB::table($table)->where('user_id', $userId)->delete();
    }
}
