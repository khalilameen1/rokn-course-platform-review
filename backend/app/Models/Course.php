<?php

namespace App\Models;

use App\Services\ArabicSearchNormalizer;
use App\Support\AdminStudentSearch;
use App\Support\PublicDiskUrl;
use App\Traits\HasPhoto;
use App\Traits\InvalidatesCourseCatalogue;
use App\Traits\RecordsStaffChanges;
use App\Traits\ResolvesLocalizedAttributes;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @property int $authoring_version
 * @property int|null $last_published_authoring_version
 */
class Course extends Model
{
    //
    use HasFactory, HasPhoto, InvalidatesCourseCatalogue, ResolvesLocalizedAttributes, SoftDeletes;
    use RecordsStaffChanges;

    public const BADGE_TRACKS = ['professional' => 'مهني', 'freelance' => 'فريلانس'];

    public function hasBadgeTrack(): bool
    {
        return isset(self::BADGE_TRACKS[$this->badge_track]);
    }

    protected $fillable = [
        'name_ar', 'name_en', 'description_ar', 'description_en', 'image', 'grade_id', 'teacher_id', 'store_id',
        'price', 'price_before_discount', 'currency', 'course_type',
        'is_main_course', 'is_coming_soon', 'is_catalog_visible', 'authoring_version', 'authoring_request_id', 'home_sort_order',
        'last_published_authoring_version', 'published_at',
        'catalog_badge_ar', 'catalog_badge_en', 'catalog_badge_tone',
        'search_keywords_ar', 'search_keywords_en', 'search_title_normalized', 'search_terms_normalized',
        'ai_chat_enabled',
        'chat_attachments_enabled', 'chat_attachment_max_files',
        'attachment_prompt_enabled', 'attachment_prompt_at_seconds', 'attachment_prompt_title',
        'attachment_prompt_body', 'attachment_prompt_button_text',
        'level_id', 'awards_badge', 'badge_track', 'certificate_text_template_key',
        'created_at', 'updated_at', 'path_id',
    ];

    protected $photoModel = 'App\Models\Photo';

    protected $casts = [
        'is_main_course' => 'boolean',
        'is_coming_soon' => 'boolean',
        'is_catalog_visible' => 'boolean',
        'authoring_version' => 'integer',
        'last_published_authoring_version' => 'integer',
        'published_at' => 'immutable_datetime',
        'home_sort_order' => 'integer',
        'ai_chat_enabled' => 'boolean',
        'chat_attachments_enabled' => 'boolean',
        'chat_attachment_max_files' => 'integer',
        'attachment_prompt_enabled' => 'boolean',
        'attachment_prompt_at_seconds' => 'integer',
        'awards_badge' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (Course $course): void {
            if (! $course->isDirty([
                'name_ar', 'name_en', 'description_ar', 'description_en',
                'search_keywords_ar', 'search_keywords_en',
            ])) {
                return;
            }

            $normalizer = app(ArabicSearchNormalizer::class);
            [$course->search_title_normalized, $course->search_terms_normalized] = $normalizer->courseIndex($course);
        });
    }

    public function publishedRevision(): int
    {
        // Authoring edits must not replace the revision already exposed to learners.
        return (int) ($this->last_published_authoring_version ?: $this->authoring_version);
    }

    public function checkoutRevision(): int
    {
        return max(1, $this->publishedRevision());
    }

    public function allowsContentEditing(): bool
    {
        return (bool) $this->is_coming_soon;
    }

    /** Public catalogue delivery; the authoring image still points to its original. */
    public function getCatalogueImageAttribute(): ?string
    {
        $preview = trim((string) $this->photo?->preview_path);

        return $preview !== ''
            ? PublicDiskUrl::from($preview)
            : $this->image;
    }

    /** Literal staff lookup; publication and archive filters belong to the caller. */
    public function scopeNameContains(Builder $query, string $search): Builder
    {
        $pattern = '%'.AdminStudentSearch::escape($search).'%';

        return $query->where(fn (Builder $names) => $names
            ->whereRaw("name_ar LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("name_en LIKE ? ESCAPE '!'", [$pattern]));
    }

    public function scopeVisibleInCatalog($query)
    {
        // Publication controls learning access. Catalogue visibility controls
        // discovery. Keeping these two states independent lets an existing
        // learner finish an unlisted course without leaking it to home,
        // search, grades, paths or a guessed public details URL.
        return $query->where('is_catalog_visible', true);
    }

    // Computed attributes for backward compatibility
    public function getTitleAttribute()
    {
        return $this->localizedValue('name_ar', 'name_en');
    }

    public function getDescriptionAttribute()
    {
        return $this->localizedValue('description_ar', 'description_en');
    }

    public function setTitleAttribute($value)
    {
        $this->attributes['name_ar'] = $value;
        $this->attributes['name_en'] = $value;
    }

    public function setDescriptionAttribute($value)
    {
        $this->attributes['description_ar'] = $value;
        $this->attributes['description_en'] = $value;
    }

    /** @return HasMany<CourseSection, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(CourseSection::class)->orderBy('order');
    }

    /** @return HasMany<CourseModule, $this> */
    public function modules(): HasMany
    {
        return $this->hasMany(CourseModule::class)->orderBy('order');
    }

    public function lessons(): HasMany
    {
        return $this->hasMany('App\Models\Lesson', 'list_id', 'id');
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsTo<Level, $this> */
    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    /** @return HasMany<SocialGroup, $this> */
    public function socialGroups(): HasMany
    {
        return $this->hasMany(SocialGroup::class, 'list_id');
    }

    /**
     * Get the course type name in Arabic.
     */
    public function getCourseTypeNameAttribute()
    {
        switch ($this->course_type) {
            case 'online':
                return 'أونلاين';
            default:
                return 'أونلاين';
        }
    }

    /**
     * Get the PDFs associated with this course.
     *
     * @return HasMany<CoursePdf, $this>
     */
    public function pdfs(): HasMany
    {
        return $this->hasMany(CoursePdf::class)->ordered();
    }

    /**
     * Get active PDFs for this course.
     */
    public function activePdfs(): HasMany
    {
        return $this->hasMany(CoursePdf::class)->active()->ordered();
    }

    /**
     * Get the classifications for this course.
     */
    public function classifications(): BelongsToMany
    {
        return $this->belongsToMany(Classification::class, 'classification_course');
    }

    /**
     * Get the path associated with this course.
     */
    public function coursePath(): BelongsTo
    {
        return $this->belongsTo(Path::class, 'path_id');
    }

    /**
     * Get the ratings for this course.
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(CourseRating::class)
            ->whereBetween('rating', CourseRating::bounds());
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * A course is playable only after it leaves draft/coming-soon state and
     * owns at least one live section. Catalogue visibility is deliberately
     * separate: a published course may be hidden from discovery while its
     * existing students keep learning.
     */
    public function isPublishedForLearning(): bool
    {
        if ((bool) $this->is_coming_soon) {
            return false;
        }

        if (array_key_exists('sections_exists', $this->attributes)) {
            return (bool) $this->getAttribute('sections_exists');
        }

        if (array_key_exists('sections_count', $this->attributes)) {
            return (int) $this->attributes['sections_count'] > 0;
        }

        return $this->relationLoaded('sections')
            ? $this->sections->isNotEmpty()
            : $this->sections()->exists();
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopePublishedForLearning(Builder $query): Builder
    {
        return $query->where('is_coming_soon', false)->whereHas('sections');
    }

    public function hasNeverBeenPublished(): bool
    {
        return (bool) $this->is_coming_soon
            && $this->published_at === null
            && (int) ($this->last_published_authoring_version ?? 0) < 1;
    }

    public function requiresUnlisting(): bool
    {
        return ! $this->hasNeverBeenPublished()
            || ($this->getAttribute('enrollments_exists') ?? $this->enrollments()->exists())
            || ($this->getAttribute('orders_exists') ?? $this->orders()->exists());
    }

    public function attachmentPromptAtSeconds(): int
    {
        return max(0, (int) (
            $this->attachment_prompt_at_seconds ?? config('course_attachments.prompt.at_seconds')
        ));
    }

    /** Discovery/new enrollment is separate from an existing student's rights. */
    public function isAvailableForNewPurchase(): bool
    {
        return (bool) $this->is_catalog_visible && $this->isPublishedForLearning();
    }

    /** @return HasMany<CourseEnrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(CourseEnrollment::class);
    }

    /** @return HasMany<CourseEnrollment, $this> */
    public function activeEnrollments(): HasMany
    {
        return $this->enrollments()
            ->whereHas('user', function ($users) {
                $users->whereNull('users.deleted_at')->students();
            })
            ->active();
    }

    /** @return HasMany<CourseAccessPlan, $this> */
    public function accessPlans(): HasMany
    {
        return $this->hasMany(CourseAccessPlan::class)->orderBy('sort_order');
    }

    /**
     * Get the average rating for this course.
     */
    public function getAverageRatingAttribute($value): float
    {
        $average = array_key_exists('ratings_avg_rating', $this->attributes)
            ? $this->attributes['ratings_avg_rating']
            : ($this->relationLoaded('ratings')
                ? $this->ratings->avg('rating')
                : $this->ratings()->avg('rating'));

        return $average !== null ? round((float) $average, 1) : 0.0;
    }

    /**
     * Read aggregates selected by the catalogue query without lazy-loading ratings.
     * Missing aggregates stay empty in display-only previews.
     *
     * @return array{count:int, average:float|null}
     */
    public function loadedRatingSummary(): array
    {
        $count = max(0, (int) ($this->attributes['ratings_count'] ?? 0));

        return [
            'count' => $count,
            'average' => $count > 0 && isset($this->attributes['ratings_avg_rating'])
                ? $this->average_rating
                : null,
        ];
    }

    /**
     * Get the total number of ratings for this course.
     */
    public function getRatingsCountAttribute($value): int
    {
        if ($value !== null) {
            return max(0, (int) $value);
        }

        return $this->relationLoaded('ratings')
            ? $this->ratings->count()
            : $this->ratings()->count();
    }

    /**
     * Get the teachers associated with this course.
     */
    /** Match the primary teacher and the multi-teacher assignments without counting either twice. */
    public function scopeAssignedToTeacher(Builder $query, int|Expression $teacherId): Builder
    {
        return $query->where(function (Builder $courses) use ($teacherId): void {
            $courses->where('courses.teacher_id', $teacherId)
                ->orWhereExists(function (QueryBuilder $assignments) use ($teacherId): void {
                    $assignments->selectRaw('1')
                        ->from('course_teacher')
                        ->whereColumn('course_teacher.course_id', 'courses.id')
                        ->where('course_teacher.teacher_id', $teacherId);
                });
        });
    }

    /** @param Builder<Course> $query */
    public function scopeWithPublicTeachingTeam(Builder $query): void
    {
        $query->with([
            'teacher' => fn ($teacher) => $teacher->scopes('visibleCourseTeacher'),
            'teacher.photo',
            'teachers' => fn ($teachers) => $teachers->where('users.active', true)->orderBy('users.id'),
            'teachers.photo',
        ]);
    }

    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'course_teacher', 'course_id', 'teacher_id')
                    // Legacy instructors were administrator accounts before a
                    // dedicated teacher role existed. Keep them visible while
                    // every newly created instructor uses the least-privilege
                    // teacher role.
            ->whereIn('users.role', ['teacher', 'admin'])
            ->withTimestamps();
    }

    /**
     * Get the primary teacher for this course (backward compatibility).
     */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }
}
