<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Lesson;

/** Learner preview projection of already-published media state; never reconstructs it. */
final class LessonMediaDeliveryService
{
    public function __construct(private readonly BunnyDeliveryService $delivery) {}

    /**
     * Get video data for a lesson, including signed URLs if using Bunny
     */
    public function forLesson(Lesson $lesson): array
    {
        $data = [
            'video_source_type' => 'bunny',
            'video_link' => null,
            'bunny_video_url' => null,
            'bunny_video_expires_at' => null,
        ];

        if ($lesson->usesBunnyVideo()) {
            $lesson->loadMissing('mediaState');
        }
        if ($lesson->hasReadyMediaState()) {
            // Reuse the same signed HLS delivery contract as the authenticated player.
            $signedUrl = $this->delivery->videoPlayback($lesson->bunny_video_id);
            if ($signedUrl) {
                $data['bunny_video_url'] = $signedUrl['url'];
                $data['bunny_video_expires_at'] = $signedUrl['expires_at'];
            }
        }

        return $data;
    }
}
