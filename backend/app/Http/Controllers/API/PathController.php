<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\PathResource;
use App\Models\Course;
use App\Models\Path;
use App\Models\User;
use App\Services\ApiResponseService;
use App\Services\CourseCatalogueQueryService;
use App\Services\CourseDurationService;
use App\Services\UserPathProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PathController extends Controller
{
    public function __construct(
        private readonly ApiResponseService $responses,
        private readonly CourseDurationService $duration,
        private readonly CourseCatalogueQueryService $catalogue,
        private readonly UserPathProgressService $progress
    ) {}

    public function index(Request $request): JsonResource
    {
        $options = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100']);
        $query = $this->catalogue->publicPaths()->orderBy('id');
        $page = isset($options['per_page']) ? $query->paginate((int) $options['per_page']) : null;
        $paths = $page?->getCollection() ?? $query->get();
        $paths->each(fn (Path $path) => $this->attachAvailableLevels($path));
        $this->duration->attachMany(
            $paths->flatMap(fn (Path $path) => $path->courses)->unique('id')->values()
        );

        return $this->responses->resource(
            PathResource::collection($page ?? $paths),
            'تم تحميل المسارات'
        );
    }

    public function show(int|string $id): JsonResource
    {
        $path = $this->catalogue->publicPaths()
            ->findOrFail($id);
        $this->attachAvailableLevels($path);
        $this->duration->attachMany($path->courses->unique('id')->values());

        return $this->responses->resource(
            new PathResource($path),
            'تم تحميل المسار'
        );
    }

    public function userPaths(): JsonResponse
    {
        /** @var User $user */
        $user = auth('api')->user();

        return $this->responses->success(
            $this->progress->forUser($user),
            'تم تحميل تقدمك في المسارات'
        );
    }

    private function attachAvailableLevels(Path $path): void
    {
        // Coming-soon cards can be listed before their level is reachable.
        $path->setRelation(
            'availableLevels',
            Path::orderedLevelsForCourses($path->courses->filter(
                fn (Course $course): bool => $course->isPublishedForLearning()
            ))
        );
    }
}
