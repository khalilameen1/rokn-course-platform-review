<?php

declare(strict_types=1);

namespace App\Support;

final class PlaybackQuality
{
    /** @return list<string> */
    public static function resolutions(): array
    {
        return array_keys(config('learner_contracts.playback_bitrates_kbps'));
    }

    /** @return list<string> */
    public static function options(): array
    {
        return ['auto', ...self::resolutions()];
    }
}
