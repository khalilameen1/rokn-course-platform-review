<?php

namespace App\Http\Resources;

use App\Services\SavedLessonCover;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SavedFolderResource extends JsonResource
{
    /**
     * @param  Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'image' => $this->resolveFolderImage(),
            'lessons_count' => (int) ($this->lessons_count ?? 0),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function resolveFolderImage(): string
    {
        // SavedLibraryService::folders loads only the newest saved lesson.
        $firstLesson = $this->relationLoaded('lessons')
            ? $this->lessons->first()
            : null;

        return SavedLessonCover::for(
            $firstLesson,
            $firstLesson?->relationLoaded('course') ? $firstLesson->course?->image : null
        );
    }

}
