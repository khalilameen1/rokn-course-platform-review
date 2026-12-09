<?php

namespace App\Models;

use App\Support\CourseAccessPlanSnapshot;
use App\Traits\InvalidatesCourseCatalogue;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CourseEnrollment extends Model
{
    use HasFactory, InvalidatesCourseCatalogue;

    /**
     * Catalogue cards only depend on the number of active student
     * enrollments. Progress/completion and entitlement bookkeeping update the
     * same row frequently; invalidating every catalogue page for those writes
     * turns one learner finishing a section into a cache stampede for all
     * learners without changing anything shown on a course card.
     */
    public function shouldInvalidateCourseCatalogue(): bool
    {
        if ($this->wasRecentlyCreated || ! $this->exists) {
            return true;
        }

        return $this->wasChanged([
            'course_id',
            'user_id',
            'is_active',
            'expires_at',
        ]);
    }

    protected $fillable = [
        'user_id',
        'course_id',
        'order_id',
        'access_plan_id',
        'access_plan_snapshot',
        'access_plan_order_id',
        'enrolled_at',
        'expires_at',
        'is_active',
        'access_granted_at',
        'completed_curriculum_revision',
        'curriculum_completed_at',
        'completed_with_projects',
    ];

    protected $casts = [
        'enrolled_at' => 'datetime',
        'expires_at' => 'datetime',
        'access_granted_at' => 'datetime',
        'curriculum_completed_at' => 'immutable_datetime',
        'completed_curriculum_revision' => 'integer',
        'completed_with_projects' => 'boolean',
        'is_active' => 'boolean',
        'access_plan_snapshot' => 'array',
        'access_plan_order_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the user for this enrollment.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * Get the course for this enrollment.
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * Get the order for this enrollment.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<CourseAccessPlan, $this> */
    public function accessPlan(): BelongsTo
    {
        return $this->belongsTo(CourseAccessPlan::class, 'access_plan_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function accessPlanOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'access_plan_order_id');
    }

    /** @return HasOne<AiEntitlementUsage, $this> */
    public function aiUsage(): HasOne
    {
        return $this->hasOne(AiEntitlementUsage::class, 'enrollment_id');
    }

    /** One enrollment owns one independent budget aggregate per AI feature. */
    public function aiUsages(): HasMany
    {
        return $this->hasMany(AiEntitlementUsage::class, 'enrollment_id');
    }

    /** @return HasMany<FinancialEntitlementHold, $this> */
    public function financialHolds(): HasMany
    {
        return $this->hasMany(FinancialEntitlementHold::class, 'enrollment_id');
    }

    protected static function booted(): void
    {
        static::saving(function (CourseEnrollment $enrollment): void {
            $enrollment->assertCompletionTransition();

            if (
                ! $enrollment->exists
                || $enrollment->isDirty(['access_plan_id', 'access_plan_snapshot'])
            ) {
                CourseAccessPlanSnapshot::assertValidForPlan(
                    $enrollment->access_plan_id !== null
                        ? (int) $enrollment->access_plan_id
                        : null,
                    $enrollment->access_plan_snapshot
                );
            }

            if (
                ! (bool) $enrollment->is_active
                || ! $enrollment->order_id
            ) {
                return;
            }

            $held = FinancialEntitlementHold::query()
                ->where('user_id', $enrollment->user_id)
                ->where('course_id', $enrollment->course_id)
                ->where('course_order_id', $enrollment->order_id)
                ->where('status', FinancialEntitlementHold::STATUS_ACTIVE)
                ->where('entitlement_scope', 'course')
                ->exists();
            if ($held) {
                throw new \DomainException(
                    'Course access is on hold while its source payment is under financial review.'
                );
            }
        });
    }

    /** Watching may become earned completion once; an earned record never changes. */
    private function assertCompletionTransition(): void
    {
        if (
            ! $this->exists
            || $this->getOriginal('completed_curriculum_revision') === null
            || ! $this->isDirty([
                'completed_curriculum_revision',
                'curriculum_completed_at',
                'completed_with_projects',
            ])
        ) {
            return;
        }

        // CurriculumCompletionService verifies the newly required projects
        // under the enrollment lock before this one-way promotion. Its time
        // and revision describe the earned curriculum, not the earlier watching.
        // Null scope is a legacy earned record, never a watch-only exception.
        if (
            $this->getOriginal('completed_with_projects') === false
            && $this->completed_with_projects === true
            && (int) $this->completed_curriculum_revision > 0
            && $this->curriculum_completed_at !== null
        ) {
            return;
        }

        throw new \LogicException('Earned curriculum completion is immutable.');
    }

    /**
     * Scope for active enrollments.
     */
    public function scopeActive($query)
    {
        return $query
            ->where('is_active', true)
            ->where(function ($active): void {
                $active->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeAvailableForLearning(Builder $query, bool $includeEarnedCertificates = false): Builder
    {
        return $query
            ->where(function (Builder $eligible) use ($includeEarnedCertificates): void {
                $eligible->where(function (Builder $current): void {
                    $current->active()
                        ->whereHas('course', fn (Builder $courses) => $courses
                            ->where('is_coming_soon', false)->whereHas('sections'));
                });

                // Only the certificates surface includes earned achievements
                // whose learning access has ended. The learning list still
                // offers only currently playable courses.
                if ($includeEarnedCertificates) {
                    $eligible->orWhere(fn (Builder $earned) => $earned
                        ->where('completed_curriculum_revision', '>', 0)
                        ->whereHas('course'));
                }
            })
            ->whereDoesntHave('financialHolds', static function (Builder $holds): void {
                $holds->whereColumn('course_order_id', 'course_enrollments.order_id')
                    ->where('status', FinancialEntitlementHold::STATUS_ACTIVE)
                    ->where('entitlement_scope', 'course');
            });
    }

    /**
     * Scope for expired enrollments.
     */
    public function scopeExpired($query)
    {
        return $query->where('expires_at', '<', now());
    }

    /**
     * Check if enrollment is active.
     */
    public function isActive()
    {
        return $this->is_active && ($this->expires_at === null || $this->expires_at > now());
    }

    /**
     * Check if enrollment is expired.
     */
    public function isExpired()
    {
        return $this->expires_at !== null && $this->expires_at < now();
    }

    /**
     * Revoke access to the course.
     */
    public function revokeAccess()
    {
        $this->update([
            'is_active' => false,
        ]);
    }
}
