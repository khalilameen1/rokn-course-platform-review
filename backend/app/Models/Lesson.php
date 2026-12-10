<?php

namespace App\Models;

use App\Traits\InvalidatesCourseCatalogue;
use App\Traits\ResolvesLocalizedAttributes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class Lesson extends Model
{
    use HasFactory, InvalidatesCourseCatalogue, ResolvesLocalizedAttributes;

    //	id	list_id	title	description	video_link	file_link1	file_link2	created_at	updated_at
    protected $fillable = [
        'list_id',
        'title',
        'title_ar',
        'title_en',
        'description',
        'description_ar',
        'description_en',
        'is_opened',
        'video_link',
        'video_source_type',
        'bunny_video_id',
        'thumbnail_path',
        'duration_minutes',
        'file_link1',
        'priority',
        'file_link2',
        'created_at',
        'updated_at',
    ];

    /**
     * Get the title attribute based on Accept-Language header.
     */
    public function getTitleAttribute()
    {
        return $this->localizedValueOrRaw('title_ar', 'title_en', 'title');
    }

    /**
     * Get the description attribute based on Accept-Language header.
     */
    public function getDescriptionAttribute()
    {
        return $this->localizedValueOrRaw('description_ar', 'description_en', 'description');
    }

    /**
     * Check if this lesson uses Bunny.net for video
     */
    public function usesBunnyVideo(): bool
    {
        return $this->video_source_type === 'bunny' && ! empty($this->bunny_video_id);
    }

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo('App\Models\Course', 'list_id', 'id');
    }

    /** Only lessons that still belong to a live, top-level learning graph. */
    public function scopePublishedLearningGraph($query)
    {
        return $query
            ->whereHas('course', fn (Builder $courses) => $courses->scopes('publishedForLearning'))
            ->whereHas('courseSection', function ($sections): void {
                $sections->whereColumn('course_sections.course_id', 'lessons.list_id');
            });
    }

    /** @return MorphOne<CourseSection, $this> */
    public function courseSection(): MorphOne
    {
        return $this->morphOne(CourseSection::class, 'sectionable');
    }

    /** @return BelongsToMany<SavedFolder, $this> */
    public function savedFolders(): BelongsToMany
    {
        return $this->belongsToMany(SavedFolder::class, 'saved_folder_lessons')
            ->withTimestamps();
    }

    /** @return HasOne<LessonMediaState, $this> */
    public function mediaState(): HasOne
    {
        return $this->hasOne(LessonMediaState::class);
    }

    public function providerDurationSeconds(): ?int
    {
        $duration = (int) ($this->relationLoaded('mediaState')
            ? $this->mediaState?->duration_seconds
            : $this->mediaState()->value('duration_seconds'));

        return $duration > 0 ? $duration : null;
    }

    /** @return array{duration_minutes: int, duration_seconds: ?int} */
    public function displayDuration(): array
    {
        $state = $this->relationLoaded('mediaState') ? $this->mediaState : null;
        $seconds = $state && $state->matchesLessonSource($this) ? $this->providerDurationSeconds() : null;

        return [
            'duration_minutes' => $seconds === null ? max(0, (int) $this->duration_minutes) : (int) ceil($seconds / 60),
            'duration_seconds' => $seconds,
        ];
    }

    public function isPlayablePreview(): bool
    {
        return (bool) $this->is_opened && $this->hasReadyMediaState();
    }

    /** @param Builder<Lesson> $query */
    public function scopePlayablePreview(Builder $query): void
    {
        $query->where('is_opened', true)
            ->whereHas('mediaState', static function (Builder $states): void {
                $states->matchingLessonSource()
                    ->where('status', 'ready')
                    ->where('duration_seconds', '>', 0)
                    ->whereNotNull('last_reconciled_at')
                    ->whereNot(fn (Builder $state) => $state->quarantined());
            });
    }

    /** A lesson is playable only when its loaded authoritative generation is ready. */
    public function hasReadyMediaState(): bool
    {
        if (! $this->relationLoaded('mediaState')) {
            return false;
        }

        $state = $this->mediaState;

        return $state !== null
            && $state->matchesLessonSource($this)
            && $state->status === 'ready'
            && $this->providerDurationSeconds() !== null
            && $state->last_reconciled_at !== null
            && ! $state->isQuarantined();
    }

    /** @return HasMany<PlaybackSession, $this> */
    public function playbackSessions(): HasMany
    {
        return $this->hasMany(PlaybackSession::class);
    }
}
