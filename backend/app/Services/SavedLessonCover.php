<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Lesson;
use App\Support\PublicDiskUrl;

final class SavedLessonCover
{
    public static function for(?Lesson $lesson, ?string $courseImage): string
    {
        if ($lesson === null) {
            return asset('images/default-folder.png');
        }

        $thumbnail = trim((string) $lesson->thumbnail_path);
        $image = $thumbnail !== '' && $lesson->hasReadyMediaState()
            ? app(BunnyDeliveryService::class)->storageUrl($thumbnail)
            : null;
        $image ??= self::publicLessonImage($lesson->getAttribute('image'));
        $image ??= $courseImage ?: null;
        return $image ?? asset('images/default-folder.png');
    }

    private static function publicLessonImage(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (str_starts_with(strtolower($value), 'https://')) {
            return $value;
        }
        if (str_starts_with(ltrim($value, '/'), 'storage/')) {
            return PublicDiskUrl::from($value);
        }

        return asset(ltrim($value, '/'));
    }
}
