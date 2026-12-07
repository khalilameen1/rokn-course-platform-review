<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Services\CoursePlanEconomicsService;
use App\Services\CoursePublishingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CoursePublishingPriceFloorMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'course_plans.economics_configured' => true,
            'course_plans.net_usd_per_paid_coin' => 0.01,
            'course_plans.ai_cost_safety_multiplier' => 2,
            'course_plans.target_contribution_margin_percent' => 40,
        ]);
    }

    public function test_cash_floor_uses_the_discounted_egp_quote_and_coins_cannot_substitute_for_a_price(): void
    {
        \App\Models\Setting::query()->firstOrCreate([])->forceFill([
            'openrouter_usd_to_egp_rate' => 50, 'reward_discount_percent' => 20,
        ])->save();
        config(['course_plans.net_egp_per_charged_egp' => 0.9]);
        $terms = ['price_egp' => 5, 'delivery_cost_usd' => 3.6];
        $quote = app(CoursePlanEconomicsService::class)->evaluate($terms);
        self::assertFalse($quote['meets_floor']);
        $issues = $this->planIssues([
            CourseAccessPlan::BASIC => $terms,
            CourseAccessPlan::GUIDED => ['price_coins' => 90000, 'delivery_cost_usd' => 0],
            CourseAccessPlan::MENTOR => ['price_egp' => 900, 'delivery_cost_usd' => 0],
        ]);

        self::assertContains("الفئة «basic» تحتاج سعرًا لا يقل عن {$quote['required_price_egp']} جنيه", $issues);
        self::assertContains('أضف سعر الفئة «guided» بالجنيه قبل النشر', $issues);
    }

    /** @param array<string, array<string, mixed>> $terms @return list<string> */
    private function planIssues(array $terms): array
    {
        $plans = collect($terms)->map(fn (array $values, string $code): CourseAccessPlan => (new CourseAccessPlan)->forceFill([
            'code' => $code, 'name_ar' => $code, 'is_active' => true,
            'chat_enabled' => false, 'project_feedback_level' => CourseAccessPlan::FEEDBACK_PASS_ONLY,
            ...$values,
        ]))->values();
        $course = new Course;
        $course->setRelation('accessPlans', $plans);

        return app(CoursePublishingService::class)->audit($course)['issues'];
    }
}
