<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property bool|0|1 $trainer_requested
 */
final class CourseChatTurn extends Model
{
    public const QUEUED = 'queued';

    public const STREAMING = 'streaming';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $guarded = [];

    protected $casts = [
        'completed_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function hasExpired(): bool
    {
        return $this->expires_at->lte(now());
    }
}
