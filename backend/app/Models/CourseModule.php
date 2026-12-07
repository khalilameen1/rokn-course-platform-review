<?php

namespace App\Models;

use App\Services\CourseRevisionLearnerReadService;
use App\Support\RoknLocale;
use App\Traits\ResolvesLocalizedAttributes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CourseModule extends Model
{
    use HasFactory, ResolvesLocalizedAttributes;

    protected $fillable = [
        'course_id',
        'title',
        'description',
        'title_ar',
        'title_en',
        'description_ar',
        'description_en',
        'order',
    ];

    /**
     * Get the title attribute based on Accept-Language header.
     */
    public function getTitleAttribute()
    {
        if (! array_key_exists('title_ar', $this->attributes) && ! array_key_exists('title_en', $this->attributes)) {
            return $this->attributes['title'] ?? null;
        }

        return $this->localizedValue('title_ar', 'title_en', 'title');
    }

    public function outlineTitle(): string
    {
        return $this->title ?: (RoknLocale::isArabic() ? 'الوحدة ' : 'Module ').$this->order;
    }

    /**
     * Get the description attribute based on Accept-Language header.
     */
    public function getDescriptionAttribute()
    {
        if (! array_key_exists('description_ar', $this->attributes) && ! array_key_exists('description_en', $this->attributes)) {
            return $this->attributes['description'] ?? null;
        }

        return $this->localizedValue('description_ar', 'description_en', 'description');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(CourseSection::class, 'module_id')->orderBy('order');
    }

    public function projectSection(): HasOne
    {
        return $this->hasOne(CourseSection::class, 'module_id')
            ->where('sectionable_type', Project::class);
    }

    public function hasProject(): bool
    {
        return $this->sections()
            ->where('sectionable_type', Project::class)
            ->exists();
    }

    /**
     * Get the project for this module (through project section).
     */
    public function getProjectAttribute()
    {
        $projectSection = $this->projectSection;

        return $projectSection ? $projectSection->project : null;
    }

    public function userPassedProject(int $userId): bool
    {
        $project = $this->project;

        if (! $project) {
            return true; // No project means module is passable
        }

        return app(CourseRevisionLearnerReadService::class)
            ->passedProjectIds($userId, [(int) $project->id])
            ->contains((int) $project->id);
    }

    /** Get the learner's latest canonical submission for this project. */
    public function getUserProjectSubmission(int $userId): ?ProjectSubmission
    {
        $project = $this->project;

        if (! $project) {
            return null;
        }

        return app(CourseRevisionLearnerReadService::class)
            ->projectSubmissions($userId, [(int) $project->id])
            ->get((int) $project->id);
    }

    /**
     * Scope to order modules.
     */
    public function scopeOrdered($query)
    {
        return $query->orderBy('order');
    }
}
