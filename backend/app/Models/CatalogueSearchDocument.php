<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ArabicSearchNormalizer;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

/** A catalogue import reads the published aggregate including teacher and category edits. */
final class CatalogueSearchDocument extends Model
{
    use Searchable;

    protected $table = 'courses';

    public function searchableAs(): string
    {
        return config('scout.prefix').'rokn_course_catalogue';
    }

    public static function fromCourse(Course $course): array
    {
        $normalizer = app(ArabicSearchNormalizer::class);
        $names = $course->teachers->concat([$course->teacher])->filter()
            ->flatMap(fn (User $teacher): array => [$teacher->getRawOriginal('name'), $teacher->name_ar, $teacher->name_en])
            ->values()->merge($course->classifications->flatMap(fn ($item): array => [$item->name_ar, $item->name_en]));
        $fields = static function (array $values): array {
            $parts = [];
            foreach (array_filter($values, fn ($value): bool => $value !== null && $value !== '') as $value) {
                // Keep each Meilisearch facet below its byte limit. Overlap covers an admitted 48-character search.
                for ($at = 0, $length = mb_strlen($value); $at < $length; $at += 64) {
                    $parts[] = mb_substr($value, $at, 112);
                    if ($at + 112 >= $length) {
                        break;
                    }
                }
            }

            return array_values(array_unique($parts));
        };

        return [
            'id' => (int) $course->getKey(),
            'terms' => $fields([$course->search_title_normalized, $course->search_terms_normalized]),
            'related' => $fields($names->map(fn ($name): string => $normalizer->normalize($name))->all()),
        ];
    }
}
