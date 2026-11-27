<?php

return [
    'api_key' => env('OPENROUTER_API_KEY'),
    'endpoint' => env('OPENROUTER_ENDPOINT', 'https://openrouter.ai/api/v1/chat/completions'),
    // Course chat and project review/report use the same frontier model so the
    // learner meets one coach voice. Each stays independently configurable;
    // provider failover never silently changes that choice.
    'default_model' => env('OPENROUTER_DEFAULT_MODEL', 'anthropic/claude-sonnet-5.5'),
    'project_model' => env('OPENROUTER_PROJECT_MODEL', 'anthropic/claude-sonnet-5.5'),
    // The submission gate only stops blank or clearly unrelated uploads; it
    // never grades. A small vision model is enough for that decision.
    'project_gate_model' => env('OPENROUTER_PROJECT_GATE_MODEL', 'anthropic/claude-haiku-5.5'),
    'fallback_models' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('OPENROUTER_FALLBACK_MODELS', ''))
    ))),
    // Course chat is deliberately direct. The prompt controls brevity; this
    // ceiling only prevents a useful answer from being cut in the middle.
    'reasoning_effort' => env('OPENROUTER_REASONING_EFFORT', 'none'),
    // The project report is asynchronous, so it can think before writing.
    // Thinking shares the provider output ceiling; the headroom keeps it from
    // consuming the learner-visible report and is reserved against the plan.
    'project_report_reasoning_effort' => env('OPENROUTER_PROJECT_REPORT_REASONING_EFFORT', 'medium'),
    'project_report_reasoning_headroom_tokens' => (int) env('OPENROUTER_PROJECT_REPORT_REASONING_HEADROOM_TOKENS', 2048),
    'max_tokens' => (int) env('OPENROUTER_MAX_TOKENS', 800),
    // Only models with mandatory reasoning need a separate allowance for chat.
    // This is reserved with the plan's visible reply allowance before dispatch.
    'chat_thinking_tokens' => (int) env('OPENROUTER_CHAT_THINKING_TOKENS', 1024),
    'temperature' => (float) env('OPENROUTER_TEMPERATURE', 0.35),
    'timeout_seconds' => (int) env('OPENROUTER_TIMEOUT_SECONDS', 45),
    'connect_timeout_seconds' => (int) env('OPENROUTER_CONNECT_TIMEOUT_SECONDS', 5),
    'provider_sort' => env('OPENROUTER_PROVIDER_SORT', 'latency'),
    // Learner uploads and submissions go only to providers that neither
    // retain nor train on them (owner decision, 2026-10-17). The allowed
    // models are Anthropic's, whose API endpoints satisfy this, so the live
    // provider pool is not reduced in practice.
    'provider_data_collection' => env('OPENROUTER_PROVIDER_DATA_COLLECTION', 'deny'),
    'provider_zdr' => filter_var(
        env('OPENROUTER_PROVIDER_ZDR', false),
        FILTER_VALIDATE_BOOL
    ),
    'web_search_enabled' => filter_var(
        env('OPENROUTER_WEB_SEARCH_ENABLED', true),
        FILTER_VALIDATE_BOOL
    ),
    'web_search_max_results' => (int) env('OPENROUTER_WEB_SEARCH_MAX_RESULTS', 3),
    'web_search_max_total_results' => (int) env('OPENROUTER_WEB_SEARCH_MAX_TOTAL_RESULTS', 5),
    'billing_circuit_open_seconds' => (int) env('OPENROUTER_BILLING_CIRCUIT_OPEN_SECONDS', 900),
    'global_daily_request_limit' => (int) env('OPENROUTER_GLOBAL_DAILY_REQUEST_LIMIT', 5000),
    'chat_daily_request_limit_per_user' => (int) env('OPENROUTER_CHAT_DAILY_REQUEST_LIMIT_PER_USER', 150),
    'global_daily_token_budget' => (int) env('OPENROUTER_GLOBAL_DAILY_TOKEN_BUDGET', 2100000),
    'global_monthly_token_budget' => (int) env('OPENROUTER_GLOBAL_MONTHLY_TOKEN_BUDGET', 50000000),
    'chat_history_days' => (int) env('OPENROUTER_CHAT_HISTORY_DAYS', 90),
    // OpenRouter PDF parsing is explicit so adding a PDF never silently
    // switches to a paid parser. cloudflare-ai is currently the free parser.
    'pdf_parser_engine' => env('OPENROUTER_PDF_PARSER_ENGINE', 'cloudflare-ai'),
    'attachment_provider_max_bytes' => (int) env('OPENROUTER_ATTACHMENT_PROVIDER_MAX_BYTES', 8388608),
    // Uploading is a reservation, not free permanent storage. Keep enough
    // headroom for retries while bounding abandoned input per account.
    'attachment_staging_max_files_per_user' => (int) env('OPENROUTER_ATTACHMENT_STAGING_MAX_FILES', 12),
    'attachment_staging_max_bytes_per_user' => (int) env('OPENROUTER_ATTACHMENT_STAGING_MAX_BYTES', 67108864),
    // Course-chat context never crosses a new learner session. This keeps the
    // user-visible privacy promise while preserving continuity during a real
    // study session and across lesson swipes.
    'chat_context_session_minutes' => (int) env('OPENROUTER_CHAT_CONTEXT_SESSION_MINUTES', 120),
    // A live-chat request that has not started within a minute is no longer a
    // useful response. The durable reservation remains a separate, longer
    // accounting lease and is released by the stalled-turn reconciler.
    'queue_stale_seconds' => (int) env('OPENROUTER_QUEUE_STALE_SECONDS', 60),
    // A chat turn that checkpointed within this window is still owned by its
    // worker, so status polling reads it without locking recovery work.
    'chat_poll_recovery_after_seconds' => (int) env('OPENROUTER_CHAT_POLL_RECOVERY_AFTER_SECONDS', 10),
    // A provider response is cached briefly under the same API key. This is a
    // recovery optimization for an identical request, not the correctness
    // boundary: account-level ZDR or edge eviction may disable the cache, so
    // an uncertain call is still quarantined rather than blindly repeated.
    'response_recovery_cache_ttl_seconds' => (int) env(
        'OPENROUTER_RESPONSE_RECOVERY_CACHE_TTL_SECONDS',
        900
    ),
    // An explicit allowlist still wins. Without one, the configured primary,
    // project and fallback models form the allowlist so a valid production
    // model cannot be rejected merely because a second env key was omitted.
    'allowed_models' => (static function (): array {
        $explicit = trim((string) env('OPENROUTER_ALLOWED_MODELS', ''));
        $source = $explicit !== '' ? $explicit : implode(',', [
            (string) env('OPENROUTER_DEFAULT_MODEL', 'anthropic/claude-sonnet-5.5'),
            (string) env('OPENROUTER_PROJECT_MODEL', 'anthropic/claude-sonnet-5.5'),
            (string) env('OPENROUTER_PROJECT_GATE_MODEL', 'anthropic/claude-haiku-5.5'),
            (string) env('OPENROUTER_FALLBACK_MODELS', ''),
        ]);

        return array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', $source)
        ))));
    })(),
];
