<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CourseCode;
use App\Models\DesignSetting;
use App\Support\AdminStudentSearch;
use App\Support\BusinessClock;
use App\Support\CsvCell;
use App\Support\UnicodeText;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Shared filtered selection and export rows; never authors or redeems a code. */
final class AdminCourseCodeReadService
{
    public const FILTER_CODE_LENGTH = 120;

    public const FILTER_NAME_LENGTH = 255;

    public const PDF_LIMIT = 500;

    public const STATUS_LABELS = [
        'active' => 'مفعّل',
        'inactive' => 'موقوف',
        'expired' => 'انتهت صلاحيته',
        'not_yet_active' => 'لم يبدأ بعد',
        'exhausted' => 'اكتمل عدد الاستخدامات',
    ];

    public function designSettings(): DesignSetting
    {
        return DesignSetting::getDefaultSettings();
    }

    /** Historical partial codes are readable, never treated as new course grants. */
    public function targetName(CourseCode $code): string
    {
        $code->loadMissing(['course', 'lesson']);

        return $code->targetContentName(separator: ' — ') ?? match ($code->type) {
            'course' => 'كورس غير متاح',
            'lesson' => 'مقطع غير متاح',
            'multiple_lessons' => 'مقاطع غير متاحة',
        };
    }

    /**
     * @param  array<string, mixed>  $filters  Validated scalar filters and local Y-m-d dates.
     * @return Builder<CourseCode>
     */
    public function query(array $filters, ?CarbonInterface $at = null): Builder
    {
        $query = CourseCode::query()->with(['course', 'lesson']);

        return $this->applyFilters($query, $filters, $at);
    }

    /** @param Builder<CourseCode> $query @return Builder<CourseCode> */
    public function applyFilters(Builder $query, array $filters, ?CarbonInterface $at = null): Builder
    {
        if (filled($filters['code'] ?? null)) {
            $query->whereRaw("code LIKE ? ESCAPE '!'", ['%'.AdminStudentSearch::escape(UnicodeText::identifier($filters['code'])).'%']);
        }
        if (filled($filters['name'] ?? null)) {
            $query->whereRaw("name LIKE ? ESCAPE '!'", ['%'.AdminStudentSearch::escape(UnicodeText::clean($filters['name'], false)).'%']);
        }
        foreach (['type', 'course_id', 'lesson_id'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }
        foreach (['start_date', 'expiry_date'] as $field) {
            if (! filled($filters[$field] ?? null)) {
                continue;
            }
            [$from, $to] = BusinessClock::localDayRangeUtc($filters[$field]);
            $query->where($field, '>=', $from)->where($field, '<', $to);
        }

        return $query->forAvailabilityStatus((string) ($filters['status'] ?? ''), $at);
    }

    /**
     * Includes the header and streams bounded database chunks, not the entire campaign.
     *
     * @param  array<string, mixed>  $filters
     * @return Generator<int, array<int, mixed>>
     */
    public function csvRows(array $filters): Generator
    {
        $at = now();
        yield [
            'الكود', 'الاسم', 'النوع', 'الدورة/الدرس', 'تاريخ البداية', 'تاريخ الانتهاء',
            'الاستخدامات', 'الحد الأقصى', 'منحة مؤسسية', 'نطاقات البريد', 'الحالة', 'تاريخ الإنشاء',
        ];

        foreach ($this->query($filters, $at)->lazyByIdDesc(500)->chunk(500) as $chunk) {
            $codes = $chunk->collect();
            $lessons = CourseCode::historicalLessonsById($codes);
            foreach ($codes as $code) {
                $target = $code->targetContentName($lessons) ?? 'غير محدد';
                $status = $code->availabilityStatus($at);
                yield CsvCell::row([
                    $code->code,
                    $code->name,
                    match ($code->type) {
                        'course' => 'دورة', 'lesson' => 'درس', 'multiple_lessons' => 'دروس متعددة',
                    },
                    $target,
                    $code->start_date ? BusinessClock::format($code->start_date) : '',
                    $code->expiry_date ? BusinessClock::format($code->expiry_date) : '',
                    $code->used_count,
                    $code->max_uses,
                    $code->isInstitutionalGrant() ? 'نعم' : 'لا',
                    implode(', ', $code->allowed_email_domains ?? []),
                    match ($status) {
                        'active' => 'مفعل',
                        'inactive' => 'معطل',
                        default => self::STATUS_LABELS[$status],
                    },
                    BusinessClock::format($code->created_at, 'Y-m-d H:i:s'),
                ]);
            }
        }
    }

    /**
     * One extra row lets the HTTP adapter reject oversized exports without loading them all.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object{name: string, target_content_name: string, code: string, type: 'course'|'lesson'|'multiple_lessons', max_uses: int, is_grant: bool, allowed_email_domains: array}&\stdClass>
     */
    public function pdfRows(array $filters): Collection
    {
        return $this->query($filters)->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::PDF_LIMIT + 1)->get()
            ->map(static fn (CourseCode $code): object => (object) [
                'name' => $code->name ?? 'غير محدد',
                'target_content_name' => $code->type === 'multiple_lessons'
                    ? 'دروس متعددة' : ($code->targetContentName() ?? 'غير محدد'),
                'code' => $code->code ?? 'غير محدد',
                'type' => $code->type ?? 'course',
                'max_uses' => $code->max_uses ?? 0,
                'is_grant' => $code->isInstitutionalGrant(),
                'allowed_email_domains' => $code->allowed_email_domains ?? [],
            ]);
    }
}
