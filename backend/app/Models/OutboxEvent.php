<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class OutboxEvent extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const ORDER_RELEASED_STATUSES = [self::STATUS_DELIVERED, self::STATUS_SKIPPED];

    /** @return Builder<self> */
    public function blockingPredecessors(): Builder
    {
        return self::query()
            ->where('aggregate_type', $this->aggregate_type)
            ->where('aggregate_id', $this->aggregate_id)
            ->where('id', '<', $this->id)
            ->whereNotIn('status', self::ORDER_RELEASED_STATUSES);
    }

    protected $fillable = [
        'event_key', 'topic', 'aggregate_type', 'aggregate_id', 'payload',
        'status', 'attempts', 'available_at', 'dispatched_at', 'locked_at', 'delivered_at',
        'last_error_fingerprint',
    ];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'available_at' => 'immutable_datetime',
        'dispatched_at' => 'immutable_datetime',
        'locked_at' => 'immutable_datetime',
        'delivered_at' => 'immutable_datetime',
    ];

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}
