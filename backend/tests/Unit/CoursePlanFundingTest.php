<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CourseAccessPlanService;
use App\Services\CoursePlanDefinitionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CoursePlanFundingTest extends TestCase
{
    public static function requestBudgets(): array
    {
        return [
            'disabled' => [0, 0, false],
            'unfunded' => [0, .1, false],
            'no reservation' => [1, 0, false],
            'negative reservation' => [1, -.1, false],
            'covered' => [1, .5, true],
            'exactly covered' => [1, 1, true],
            'over budget' => [1, 2, false],
        ];
    }

    #[DataProvider('requestBudgets')]
    public function test_offer_authoring_and_learner_access_agree_on_request_funding(float $budget, float $reserve, bool $allowed): void
    {
        $terms = ['chat_enabled' => true, 'chat_message_limit' => 10, 'chat_token_budget' => 1000,
            'max_output_tokens' => 500, 'ai_budget_usd' => $budget, 'request_reserve_usd' => $reserve,
            'project_feedback_level' => 'enhanced', 'project_feedback_token_budget' => 1000,
            'project_feedback_budget_usd' => $budget, 'project_feedback_reserve_usd' => $reserve,
            'project_followup_message_limit' => 10, 'project_followup_token_budget' => 1000,
            'project_followup_budget_usd' => $budget, 'project_followup_reserve_usd' => $reserve];
        $offer = app(CoursePlanDefinitionService::class)->applyAiPolicy(['price_egp' => 100], $terms, $terms);
        self::assertSame($allowed, $offer['chat_enabled']);
        self::assertSame($allowed ? 'enhanced' : 'pass_only', $offer['project_feedback_level']);

        $access = app(CourseAccessPlanService::class)->publicPayloadFromTerms($terms);
        foreach (['chat_enabled', 'project_report_enabled', 'project_thread_reply_enabled'] as $feature) {
            self::assertSame($allowed, $access[$feature]);
        }
    }
}
