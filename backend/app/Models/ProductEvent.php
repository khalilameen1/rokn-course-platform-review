<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ProductEvent extends Model
{
    public const SOURCE_SERVER = 'server';

    public const CHECKOUT_TRANSITIONS = ['checkout_quoted', 'purchase_started', 'purchase_completed'];

    public const CHECKOUT_DIMENSIONS = ['course_id'];

    public const LESSON_TRANSITIONS = ['lesson_started', 'lesson_completed'];

    public const LESSON_DIMENSIONS = ['course_id', 'lesson_id'];

    public const SERVER_TRANSITIONS = [
        ...self::CHECKOUT_TRANSITIONS, ...self::LESSON_TRANSITIONS,
        'project_submitted', 'project_passed', 'certificate_issued', 'grant_claimed', 'module_completed',
    ];

    /** @return list<string> */
    public static function clientEventNames(): array
    {
        return array_values(array_diff((array) config('product_events.allowed'), self::SERVER_TRANSITIONS));
    }

    public static function isTrustedEvent(string $name, ?string $source): bool
    {
        return $source === self::SOURCE_SERVER
            ? in_array($name, self::SERVER_TRANSITIONS, true)
            : in_array($source, (array) config('product_events.sources'), true)
                && in_array($name, self::clientEventNames(), true);
    }

    public function scopeTrustedTransitions(Builder $query): Builder
    {
        return $query->where(fn (Builder $event) => $event
            ->where(fn (Builder $server) => $server
                ->where('source', self::SOURCE_SERVER)->whereIn('event_name', self::SERVER_TRANSITIONS))
            ->orWhere(fn (Builder $client) => $client
                ->whereIn('source', (array) config('product_events.sources'))
                ->whereIn('event_name', self::clientEventNames())));
    }

    public $timestamps = false;

    protected $fillable = [
        'event_id', 'user_id', 'actor_key', 'session_key', 'event_name',
        'source', 'screen_key', 'campaign_key', 'course_id', 'module_id',
        'lesson_id', 'project_id', 'milestone', 'value', 'occurred_at',
        'received_at',
    ];

    protected $casts = [
        'occurred_at' => 'immutable_datetime',
        'received_at' => 'immutable_datetime',
        'user_id' => 'integer',
        'course_id' => 'integer',
        'module_id' => 'integer',
        'lesson_id' => 'integer',
        'project_id' => 'integer',
        'milestone' => 'integer',
        'value' => 'integer',
    ];
}
