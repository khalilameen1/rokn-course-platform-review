<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\ClassificationResource;
use App\Services\ApiResponseService;
use App\Services\CourseCatalogueQueryService;
use Illuminate\Http\JsonResponse;

final class ClassificationController extends Controller
{
    public function index(
        CourseCatalogueQueryService $catalogue,
        ApiResponseService $responses
    ): JsonResponse {
        // This endpoint returns one unpaginated snapshot, so a single publication can be retried in place.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $snapshot = $catalogue->readStablePage(1, null, $catalogue->publicClassifications(...));
            if ($snapshot['changed'] === false) {
                return $responses->success(
                    ClassificationResource::collection($snapshot['data']),
                    'تم تحميل التصنيفات',
                    200,
                    ['catalogue_revision' => $snapshot['revision']]
                );
            }
        }

        return $responses->error(
            "تغيّرت قائمة الكورسات\nنحدّثها الآن",
            409,
            ['catalogue_revision' => $snapshot['revision']],
            ['code' => 'catalogue_changed']
        );
    }
}
