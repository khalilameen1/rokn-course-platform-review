<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

final class WebhookEndpoint extends Model
{
    protected $fillable = [
        'name', 'url', 'secret', 'events', 'is_active', 'timeout_seconds',
    ];

    protected $casts = [
        'secret' => 'encrypted',
        'events' => 'array',
        'is_active' => 'boolean',
        'timeout_seconds' => 'integer',
    ];

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /** @return Collection<int, self> */
    public static function subscribers(string $topic): Collection
    {
        return self::query()->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (self $endpoint): bool => $endpoint->accepts($topic));
    }

    public function accepts(string $topic): bool
    {
        $events = $this->events ?: ['*'];

        return in_array('*', $events, true) || in_array($topic, $events, true);
    }
}
