<?php

namespace App\Models;

use App\Traits\RecordsStaffChanges;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CourseCode extends Model
{
    use HasFactory;
    use RecordsStaffChanges;

    /** @return list<string> */
    public static function normalizeEmailDomains(array|string|null $input): array
    {
        $text = is_array($input) ? implode(',', $input) : (string) $input;

        return collect(preg_split("/[,،\r\n]+/u", $text))
            ->map(fn (string $domain): string => ltrim(mb_strtolower(trim($domain)), '@'))
            ->filter(fn (string $domain): bool => $domain !== '')->unique()->values()->all();
    }

    protected static function booted(): void
    {
        static::updating(function (CourseCode $code): void {
            $domainsChanged = $code->isDirty('allowed_email_domains')
                && self::normalizeEmailDomains($code->getOriginal('allowed_email_domains')) !== self::normalizeEmailDomains($code->allowed_email_domains);
            $hasClaims = (int) $code->getOriginal('used_count') > 0 || $code->usages()->exists();
            if ($hasClaims && ($domainsChanged || $code->isDirty([
                'type',
                'course_id',
                'lesson_id',
                'lesson_ids',
                'is_grant',
                'start_date',
            ]))) {
                throw new \DomainException(
                    'بدأ استخدام هذا الكود. أوقفه وأنشئ كودًا جديدًا لتغيير عقد الإتاحة.'
                );
            }
            if (
                $code->isDirty('max_uses')
                && (int) $code->max_uses < (int) $code->used_count
            ) {
                throw new \DomainException('الحد الأقصى لا يمكن أن يقل عن الاستخدام الفعلي.');
            }
        });
    }

    public function contractInUse(): bool
    {
        return (int) $this->getOriginal('used_count') > 0 || ($this->usages_exists ?? $this->usages()->exists());
    }

    protected $fillable = [
        'code',
        'name',
        'type',
        'course_id',
        'lesson_ids',
        'lesson_id',
        'start_date',
        'expiry_date',
        'max_uses',
        'used_count',
        'is_active',
        'is_grant',
        'description',
        'allowed_email_domains',
    ];

    protected $casts = [
        'lesson_ids' => 'array',
        'start_date' => 'datetime',
        'expiry_date' => 'datetime',
        'is_active' => 'boolean',
        'is_grant' => 'boolean',
        'allowed_email_domains' => 'array',
    ];

    /**
     * Generate a unique code
     */
    public static function generateUniqueCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (self::where('code', $code)->exists());

        return $code;
    }

    /**
     * Check if code is valid (not expired, not exceeded max uses, is active)
     */
    public function isValid(): bool
    {
        return $this->availabilityStatus() === 'active';
    }

    /** @return 'inactive'|'expired'|'not_yet_active'|'exhausted'|'active' */
    public function availabilityStatus(?CarbonInterface $at = null): string
    {
        $at ??= now();

        return match (true) {
            ! $this->is_active => 'inactive',
            $this->expiry_date?->lt($at) === true => 'expired',
            $this->start_date?->gt($at) === true => 'not_yet_active',
            $this->used_count >= $this->max_uses => 'exhausted',
            default => 'active',
        };
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeForAvailabilityStatus(Builder $query, string $status, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        return match ($status) {
            'active' => $query->valid($at),
            'inactive' => $query->where('is_active', false),
            'expired' => $query->active()->where('expiry_date', '<', $at),
            'not_yet_active' => $query->active()->where('start_date', '>', $at)
                ->where(fn (Builder $current) => $current->whereNull('expiry_date')->orWhere('expiry_date', '>=', $at)),
            'exhausted' => $query->active()->withinAvailabilityWindow($at)->whereColumn('used_count', '>=', 'max_uses'),
            default => $query,
        };
    }

    public function scopeInstitutionalGrant(Builder $query): Builder
    {
        return $query->where(fn (Builder $codes) => $codes->where('is_grant', true)
            ->orWhereJsonLength('allowed_email_domains', '>', 0));
    }

    /**
     * College/institution codes are full learning grants. They intentionally
     * exclude variable-cost services (Rokn AI and certificate rendering) until
     * the learner upgrades this one course to a paid support plan.
     */
    public function isInstitutionalGrant(): bool
    {
        return (bool) $this->is_grant || collect($this->allowed_email_domains ?? [])
            ->map(fn ($domain) => trim((string) $domain))
            ->filter()
            ->isNotEmpty();
    }

    /**
     * Resolve the target for current codes and read-only historical lesson codes
     *
     * @return int|null The course ID for enrollment, or null if no course is associated
     */
    public function targetCourseId(): ?int
    {
        switch ($this->type) {
            case 'course':
                return $this->course_id;

            case 'multiple_lessons':
                return $this->course_id;

            case 'lesson':
                if ($this->lesson && $this->lesson->course) {
                    return $this->lesson->course->id;
                }
                \Log::warning('Lesson type but no lesson or course found', [
                    'lesson_id' => $this->lesson_id,
                    'has_lesson' => $this->lesson ? 'yes' : 'no',
                    'has_course' => $this->lesson && $this->lesson->course ? 'yes' : 'no',
                ]);

                return null;

            default:
                \Log::warning('Unknown code type', ['type' => $this->type]);

                return null;
        }
    }

    /**
     * Get the course associated with this code
     *
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * Get the lesson associated with this code
     *
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /**
     * Get all usages of this code
     *
     * @return HasMany<CourseCodeUsage, $this>
     */
    public function usages(): HasMany
    {
        return $this->hasMany(CourseCodeUsage::class);
    }

    /**
     * Orders that preserve this code as part of their financial provenance.
     *
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get users who have used this code
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'course_code_usages', 'course_code_id', 'user_id')
            ->withPivot('used_at', 'ip_address')
            ->withTimestamps();
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeValid(Builder $query, ?CarbonInterface $at = null): Builder
    {
        return $query->active()->withinAvailabilityWindow($at)
            ->whereColumn('used_count', '<', 'max_uses');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithinAvailabilityWindow(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where(function (Builder $q) use ($at): void {
            $q->whereNull('start_date')
                ->orWhere('start_date', '<=', $at);
        })
            ->where(function (Builder $q) use ($at): void {
                $q->whereNull('expiry_date')
                    ->orWhere('expiry_date', '>=', $at);
            });
    }

    /** @return list<int> */
    public function historicalLessonIds(): array
    {
        return $this->type === 'multiple_lessons'
            ? array_values(array_map('intval', (array) $this->lesson_ids))
            : [];
    }

    /** @param iterable<self> $codes @return Collection<int, Lesson> */
    public static function historicalLessonsById(iterable $codes): Collection
    {
        $lessonIds = collect($codes)->flatMap(fn (self $code) => $code->historicalLessonIds())
            ->filter()->unique()->values();

        return $lessonIds->isEmpty() ? collect() : Lesson::query()->whereIntegerInRaw('id', $lessonIds)
            ->orderBy('id')->get(['id', 'title', 'title_ar', 'title_en'])->keyBy('id');
    }

    /** @param Collection<int, Lesson>|null $lessons */
    public function targetContentName(?Collection $lessons = null, string $separator = ', '): ?string
    {
        return match ($this->type) {
            'course' => $this->course?->title,
            'lesson' => $this->lesson?->title,
            'multiple_lessons' => ($lessons ?? self::historicalLessonsById([$this]))
                ->only($this->historicalLessonIds())->pluck('title')->filter()->implode($separator) ?: null,
        };
    }

    /**
     * Get remaining uses
     */
    public function getRemainingUsesAttribute()
    {
        return max(0, $this->max_uses - $this->used_count);
    }

    /**
     * Check if code is expired
     */
    public function getIsExpiredAttribute()
    {
        return $this->expiry_date && now()->gt($this->expiry_date);
    }

    /**
     * Check if code is not yet active
     */
    public function getIsNotYetActiveAttribute()
    {
        return $this->start_date && now()->lt($this->start_date);
    }
}
