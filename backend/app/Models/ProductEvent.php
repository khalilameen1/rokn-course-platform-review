<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ProductEvent extends Model
{
    public const SOURCE_SERVER = 'server';

    public const CHECKOUT_TRANSITIONS = ['checkout_quoted', 'purchase_started', 'purchase_completed'];

    public const LESSON_TRANSITIONS = ['lesson_started', 'lesson_completed'];

    public const SERVER_TRANSITIONS = [...self::CHECKOUT_TRANSITIONS, ...self::LESSON_TRANSITIONS];

    public function scopeTrustedTransitions(Builder $query): Builder
    {
        return $query->where(fn (Builder $event) => $event
            ->whereNotIn('event_name', self::SERVER_TRANSITIONS)
            ->orWhere('source', self::SOURCE_SERVER));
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
