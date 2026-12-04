<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\OpenRouterRequestPolicy;
use App\Support\AiRequestTokenEstimate;
use Tests\TestCase;

final class AiRequestTokenEstimateTest extends TestCase
{
    public function test_estimate_includes_utf8_input_output_and_attachment_allowance(): void
    {
        // 4 ASCII bytes + 2 UTF-8 bytes = ceil(6 / 4), not character count.
        self::assertSame(822, AiRequestTokenEstimate::forContents(['abcd', '؟'], 800, 20));
    }

    public function test_mandatory_thinking_is_reserved_without_capping_the_chat_reply(): void
    {
        $model = 'anthropic/claude-sonnet-5.5';
        config([
            'openrouter.max_tokens' => 800,
            'openrouter.default_model' => $model,
            'openrouter.project_model' => $model,
            'openrouter.allowed_models' => [$model],
        ]);
        $terms = ['max_output_tokens' => 320];
        $limit = AiRequestTokenEstimate::projectFollowupOutputEstimate($terms);
        self::assertSame(2820, $limit);
        self::assertSame($limit, AiRequestTokenEstimate::courseChatOutputEstimate($terms));
        $request = app(OpenRouterRequestPolicy::class)->payload($model, [], 0.3, $limit, interactive: true);
        self::assertArrayNotHasKey('max_tokens', $request);
    }

    public function test_neon_chat_uses_the_reserved_thinking_budget_for_both_conversations(): void
    {
        $model = 'google/gemini-4-neon';
        config([
            'openrouter.default_model' => $model,
            'openrouter.project_model' => 'test/report',
            'openrouter.allowed_models' => [$model, 'test/report'],
            'openrouter.reasoning_effort' => 'medium',
            'openrouter.chat_thinking_tokens' => 2500,
        ]);

        $terms = ['max_output_tokens' => 320];
        $limit = AiRequestTokenEstimate::courseChatOutputEstimate($terms);
        self::assertSame(2820, $limit);
        self::assertSame($limit, AiRequestTokenEstimate::projectFollowupOutputEstimate($terms));

        $policy = app(OpenRouterRequestPolicy::class);
        $request = $policy->payload($policy->configuredModel(), [], 0.35, $limit, interactive: true);
        self::assertSame($model, $request['model']);
        self::assertSame(['effort' => 'medium', 'exclude' => true], $request['reasoning']);
        self::assertArrayNotHasKey('max_tokens', $request);

        $request = $policy->payload($model, [], 0.35, $limit, reasoningEffort: config('openrouter.project_followup_reasoning_effort'), interactive: true);
        self::assertSame(['effort' => 'medium', 'exclude' => true], $request['reasoning']);
        self::assertArrayNotHasKey('max_tokens', $request);
    }

    public function test_extraction_preserves_existing_output_caps_and_fallbacks(): void
    {
        config([
            'openrouter.max_tokens' => 800,
            'openrouter.default_model' => 'test/model',
            'openrouter.project_model' => 'test/model',
            'openrouter.allowed_models' => ['test/model'],
        ]);
        self::assertSame(800, AiRequestTokenEstimate::courseChatOutputEstimate([]));
        self::assertSame(800, AiRequestTokenEstimate::courseChatOutputEstimate(['max_output_tokens' => 0]));
        self::assertSame(80, AiRequestTokenEstimate::courseChatOutputEstimate(['max_output_tokens' => 40]));
        self::assertSame(800, AiRequestTokenEstimate::projectFollowupOutputEstimate(['max_output_tokens' => 1200]));
        self::assertSame(320, AiRequestTokenEstimate::projectFollowupOutputEstimate([]));
        self::assertSame(80, AiRequestTokenEstimate::projectFollowupOutputEstimate(['max_output_tokens' => 0]));
    }
}
