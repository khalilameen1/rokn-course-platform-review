<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\OpenRouterRequestPolicy;

/** One admission estimate, shared by offer reads and the actual request owners. */
final class AiRequestTokenEstimate
{
    public static function courseChatOutputLimit(array $terms): int
    {
        $configured = (int) config('openrouter.max_tokens', 800);

        return app(OpenRouterRequestPolicy::class)->interactiveOutputLimit(
            (int) (($terms['max_output_tokens'] ?? null) ?: $configured), 'default_model'
        );
    }

    public static function projectFollowupOutputLimit(array $terms): int
    {
        return app(OpenRouterRequestPolicy::class)->interactiveOutputLimit(
            (int) ($terms['max_output_tokens'] ?? 320), 'project_model'
        );
    }

    /**
     * A lower bound for offer/allowance reads, not admission of an arbitrary draft.
     *
     * @param  list<array<string,mixed>>  $messages  Text-only sample request
     */
    public static function minimumProjectFollowup(array $terms, array $messages): int
    {
        return self::forContents(array_column($messages, 'content'), self::projectFollowupOutputLimit($terms));
    }

    /** @param list<string> $contents Text only; attachment input is counted separately. */
    public static function forContents(array $contents, int $outputLimit, int $attachmentTokens = 0): int
    {
        return $outputLimit + (int) ceil(array_sum(array_map('strlen', $contents)) / 4)
            + max(0, $attachmentTokens);
    }
}
