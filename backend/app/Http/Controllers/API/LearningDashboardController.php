<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ApiResponseService;
use App\Services\LearningDashboardService;
use App\Services\LearningShelfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LearningDashboardController extends Controller
{
    public function __construct(
        private readonly ApiResponseService $responses,
        private readonly LearningDashboardService $dashboard
    ) {}

    public function courses(Request $request, LearningShelfService $shelf): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => 'nullable|integer|min:1|max:100',
            'shelf' => 'sometimes|boolean',
            'cursor' => 'nullable|string|max:2048',
            'include_earned_certificates' => 'sometimes|boolean',
            'course_ids' => 'sometimes|array|min:1|max:50',
            'course_ids.*' => 'integer|min:1|distinct',
            'course_id' => 'sometimes|integer|min:1',
        ]);
        /** @var User $user */
        $user = auth('api')->user();

        return $this->responses->success(
            $request->boolean('shelf') ? $shelf->firstPage($user, min(50, (int) ($validated['per_page'] ?? 24))) : $this->dashboard->forUser(
                $user,
                (int) ($validated['per_page'] ?? 100),
                $validated['cursor'] ?? null,
                $request->boolean('include_earned_certificates'),
                isset($validated['course_id']) ? (int) $validated['course_id'] : null,
                $validated['course_ids'] ?? null
            ),
            'تم تحميل كورساتك'
        );
    }
}
