<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Services\CourseAccessPlanService;
use App\Services\CourseCatalogueQueryService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LearnerCourseApiTestCase;

final class CourseCataloguePlanFactsTest extends LearnerCourseApiTestCase
{
    public static function offers(): array
    {
        return [
            'free active offer' => [0, true, false, 0.0, true, false],
            'paid active offer' => [150, true, true, 150.0, false, true],
            'unpriced active offer' => [null, true, true, null, false, true],
            'inactive free offer' => [0, false, true, null, false, false],
            'inactive cheaper offer does not change the card' => [150, true, false, 150.0, false, false, true],
        ];
    }

    #[DataProvider('offers')]
    public function test_catalogue_aggregates_and_loaded_details_agree_without_extra_queries(
        ?int $price,
        bool $active,
        bool $chat,
        ?float $expectedPrice,
        bool $expectedFree,
        bool $expectedChat,
        bool $inactiveFreeOffer = false,
    ): void {
        $course = $this->course(['name_ar' => 'Course']);
        $course->accessPlans()->update(['price_egp' => $price, 'is_active' => $active, 'chat_enabled' => $chat]);
        if ($inactiveFreeOffer) {
            $course->accessPlans()->firstOrFail()->update(['price_egp' => 0, 'is_active' => false, 'chat_enabled' => true]);
        }
        $catalogue = app(CourseCatalogueQueryService::class)
            ->withPublicPlanFacts(Course::query())->findOrFail($course->id);
        $search = app(CourseCatalogueQueryService::class)
            ->withMinimumActivePlanPrice(Course::query())->findOrFail($course->id);
        $details = $course->fresh()->load('accessPlans');
        $plans = app(CourseAccessPlanService::class);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $facts = $plans->catalogueFacts($catalogue);
            self::assertSame(['price' => $expectedPrice, 'is_free' => $expectedFree, 'chat_available' => $expectedChat], $facts);
            self::assertSame($facts, $plans->catalogueFacts($details));
            self::assertSame($facts['is_free'], $plans->catalogueFacts($search)['is_free']);
            self::assertSame($facts['price'], $plans->catalogueFacts($search)['price']);
            self::assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }
}
