<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService;
use App\Services\CourseCatalogueQueryService;
use App\Services\CoursePresentationService;
use App\Services\CourseSearchService;
use App\Support\RoknLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CourseSearchController extends Controller
{
    public function __invoke(
        Request $request,
        CourseSearchService $search,
        CourseCatalogueQueryService $catalogue,
        CoursePresentationService $presentation,
        ApiResponseService $responses
    ): JsonResponse {
        $validated = $request->validate([
            'q' => 'required_without:classification_id|nullable|string|min:1|max:'.config('learner_contracts.catalogue_search.max_characters'),
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:'.config('learner_contracts.catalogue_page_limits.search'),
            // A saved filter can outlive its classification. Return an empty page in that case.
            'classification_id' => 'nullable|integer|min:1',
            'course_type' => 'nullable|string|max:50',
            'catalogue_revision' => 'nullable|integer|min:1',
        ]);

        $page = max(1, (int) ($validated['page'] ?? 1));
        $expectedRevision = isset($validated['catalogue_revision'])
            ? (int) $validated['catalogue_revision']
            : null;
        $snapshot = $catalogue->readStablePage(
            $page,
            $expectedRevision,
            fn (int $revision): array => $presentation->searchPayload(
                $search->results($validated, $revision),
                RoknLocale::fromRequest($request)
            )
        );
        if ($snapshot['changed']) {
            return $responses->error(
                "تغيّرت نتائج البحث\nنحدّثها الآن",
                409,
                ['catalogue_revision' => $snapshot['revision']],
                ['code' => 'catalogue_changed']
            );
        }
        $results = $snapshot['data'];
        $results['catalogue_revision'] = $snapshot['revision'];

        return $responses->success(
            $results,
            'تم تحميل نتائج البحث'
        );
    }
}
