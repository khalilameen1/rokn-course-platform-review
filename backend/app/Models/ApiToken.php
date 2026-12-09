<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * One hashed, revocable app bearer. The table name comes from configuration,
 * so its columns are declared here for static analysis.
 *
 * @property string $token
 * @property int $user_id
 * @property string|null $session_id
 * @property string|null $device_id
 * @property string|null $platform
 * @property string|null $device_class
 * @property string|null $app_version
 * @property string|null $app_build
 * @property string|null $auth_provider
 * @property string|null $auth_provider_user_id
 * @property CarbonInterface|null $issued_at
 * @property CarbonInterface|null $expired_at
 * @property CarbonInterface|null $last_used_at
 * @property CarbonInterface|null $revoked_at
 * @property CarbonInterface|null $access_expires_at
 * @property int|null $refresh_generation
 * @property string|null $refresh_exchange_hash
 * @property string|null $refresh_exchange_response
 * @property string|null $reauthentication_attempt_hash
 * @property array{api_token:string,refresh_token?:string,access_expires_at?:string}|null $reauthentication_response
 */
final class ApiToken extends PersonalAccessToken
{
    protected $fillable = [];

    protected $guarded = [];

    public $timestamps = false;

    protected $primaryKey = 'token';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = [
        'token', 'refresh_exchange_hash', 'refresh_exchange_response',
        'reauthentication_attempt_hash', 'reauthentication_response',
    ];

    protected $casts = [
        'abilities' => 'json',
        'issued_at' => 'immutable_datetime',
        'expired_at' => 'immutable_datetime',
        'last_used_at' => 'immutable_datetime',
        'revoked_at' => 'immutable_datetime',
        'access_expires_at' => 'immutable_datetime',
        'refresh_generation' => 'integer',
        'reauthentication_response' => 'encrypted:array',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->setTable((string) config('multiple-tokens-auth.table', 'api_tokens'));
    }

    protected static function booted(): void
    {
        self::creating(function (self $token): void {
            $token->issued_at ??= now();
        });
    }

    public function shouldExtendLife(): bool
    {
        if ($this->access_expires_at !== null || $this->hasExpired()) {
            return false;
        }

        return $this->expired_at->isBefore(
            now()->addDays((int) config('multiple-tokens-auth.token.extend_life_at', 10))
        );
    }

    public function hasExpired(): bool
    {
        return $this->expired_at === null || $this->expired_at->lte(now());
    }

    public function accessHasExpired(): bool
    {
        return $this->access_expires_at !== null && $this->access_expires_at->lte(now());
    }

    public function scopeWhereHasExpired(Builder $query): Builder
    {
        return $query->where('expired_at', '<=', now());
    }

    public function scopeWhereHasNotExpired(Builder $query): Builder
    {
        return $query->where('expired_at', '>', now())->whereNull('revoked_at');
    }

    public function revoke(): void
    {
        $this->revoked_at = now();
        if ($this->refresh_generation !== null) {
            $this->refresh_exchange_hash = null;
            $this->refresh_exchange_response = null;
        }
        if ($this->reauthentication_attempt_hash !== null) {
            $this->reauthentication_attempt_hash = null;
            $this->reauthentication_response = null;
        }
        $this->save();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * All app tokens belong to a learner or staff user in the same session table.
     *
     * @return BelongsTo<User, $this>
     */
    public function tokenable(): BelongsTo
    {
        return $this->user();
    }

    public function getExpiresAtAttribute(): ?CarbonInterface
    {
        return $this->expired_at;
    }

    public function setExpiresAtAttribute(mixed $value): void
    {
        $this->setAttribute('expired_at', $value);
    }
}
