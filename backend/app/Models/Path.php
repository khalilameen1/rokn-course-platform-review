<?php

namespace App\Models;

use App\Traits\InvalidatesCourseCatalogue;
use App\Traits\ResolvesLocalizedAttributes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Path extends Model
{
    use HasFactory, InvalidatesCourseCatalogue, ResolvesLocalizedAttributes;

    public const MAX_COURSES = 200;

    protected $fillable = [
        'title_ar',
        'title_en',
    ];

    public function getTitleAttribute()
    {
        return $this->localizedValue('title_ar', 'title_en');
    }

    /**
     * @param  Collection<int, Course>  $courses  Reachable public courses in one path.
     * @return Collection<int, Level>
     */
    public static function orderedLevelsForCourses(Collection $courses): Collection
    {
        return $courses
            ->map(fn (Course $course): ?Level => $course->level)
            ->filter(fn (?Level $level): bool => $level !== null)
            ->unique('id')
            ->sortBy([['order', 'asc'], ['id', 'asc']], SORT_NUMERIC)
            ->values();
    }

    /**
     * Get the courses for this path.
     *
     * @return HasMany<Course, $this>
     */
    public function courses(): HasMany
    {
        return $this->hasMany(Course::class);
    }

    /**
     * Get the interests (classifications) for this path.
     */
    public function interests(): BelongsToMany
    {
        return $this->belongsToMany(Classification::class, 'classification_path');
    }
}
