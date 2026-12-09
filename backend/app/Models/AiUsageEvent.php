<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AiUsageEvent extends Model
{
    public const FEATURE_PROJECT_REVIEW = 'project_review';

    protected $guarded = [];

    protected $casts = [
        'reserved_tokens' => 'integer', 'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer', 'total_tokens' => 'integer',
        'reserved_cost_usd' => 'decimal:6', 'cost_usd' => 'decimal:6',
        'fx_rate_to_egp' => 'decimal:4', 'cost_egp' => 'decimal:6',
        'metadata' => 'array', 'reservation_expires_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function hasPendingProviderOutcome(): bool
    {
        return in_array(data_get($this->metadata, 'provider_call_state'), ['started', 'outcome_unknown'], true);
    }

    public function hasDetachedReservation(): bool
    {
        return (bool) data_get($this->metadata, 'reservation_detached', false);
    }

    /** The caller already holds this event's row lock inside the transaction. */
    public function lockReservedEntitlementUsage(): ?AiEntitlementUsage
    {
        if ($this->hasDetachedReservation()) {
            return null;
        }

        return AiEntitlementUsage::query()
            ->where('enrollment_id', $this->enrollment_id)
            ->where('feature', $this->feature)
            ->lockForUpdate()
            ->first();
    }

    /** @return BelongsTo<CourseEnrollment, $this> */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(CourseEnrollment::class);
    }

    /** @return BelongsTo<CourseAccessPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CourseAccessPlan::class, 'access_plan_id');
    }
}
