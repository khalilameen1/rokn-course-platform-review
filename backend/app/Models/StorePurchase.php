<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StorePurchase extends Model
{
    public const PROVIDER_GOOGLE = 'google';

    public const PROVIDER_APPLE = 'apple';

    protected $fillable = [
        'public_id',
        'user_id',
        'package_id',
        'order_id',
        'provider',
        'product_id',
        'external_transaction_id',
        'purchase_token_hash',
        'purchase_token',
        'environment',
        'status',
        'provider_payload',
        'verified_at',
        'finalized_at',
        'finalization_retry_at',
    ];

    protected $hidden = ['purchase_token', 'purchase_token_hash', 'provider_payload'];

    protected $casts = [
        'purchase_token' => 'encrypted',
        'provider_payload' => 'array',
        'verified_at' => 'datetime',
        'finalized_at' => 'datetime',
        'finalization_retry_at' => 'datetime',
    ];

    /**
     * Only provider-verified data may supply an external transaction ID.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeMatchingReceipt(
        Builder $query,
        string $provider,
        string $tokenHash,
        ?string $verifiedTransactionId = null
    ): Builder {
        $query->where('provider', $provider);
        if ($verifiedTransactionId === null) {
            return $query->where('purchase_token_hash', $tokenHash);
        }

        return $query->where(function (Builder $identity) use ($tokenHash, $verifiedTransactionId): void {
            $identity->where('purchase_token_hash', $tokenHash)
                ->orWhere('external_transaction_id', $verifiedTransactionId);
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<Package, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
