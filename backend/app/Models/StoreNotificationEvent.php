<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class StoreNotificationEvent extends Model
{
    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_REVIEW_REQUIRED = 'review_required';

    /** @param Builder<self> $query */
    public function scopeNeedsAttention(Builder $query): Builder
    {
        return $query->whereNull('payload->operator_review')->where(function (Builder $states): void {
            $states->where('status', self::STATUS_REVIEW_REQUIRED)->orWhere(function (Builder $stalled): void {
                $stalled->where('status', self::STATUS_RECEIVED)->where('received_at', '<=', now()->subMinutes(
                    max(5, (int) config('operations.store_notification_stale_minutes', 10))
                ));
            });
        });
    }

    /** @return Builder<StorePurchase> */
    public function googleReversalReceipts(): Builder
    {
        $payload = (array) $this->payload;
        $tokenHash = (string) ($payload['purchase_token_sha256'] ?? '');
        $receipts = StorePurchase::query()->where('provider', StorePurchase::PROVIDER_GOOGLE);

        if ($this->event_type === 'voided_purchase') {
            $orderId = trim((string) ($payload['order_id'] ?? ''));

            return $receipts->where(function (Builder $identity) use ($tokenHash, $orderId): void {
                $identity->where('purchase_token_hash', $tokenHash);
                if ($orderId !== '') {
                    $identity->orWhere('external_transaction_id', $orderId);
                }
            });
        }

        return $receipts
            ->where('purchase_token_hash', $tokenHash)
            ->where('product_id', trim((string) ($payload['product_id'] ?? '')));
    }

    protected $fillable = [
        'provider',
        'event_id',
        'event_type',
        'status',
        'payload_sha256',
        'payload',
        'error_code',
        'received_at',
        'processed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];
}
