<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\AiProviderUnavailableException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\TransferStats;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OpenRouterService
{
    public const CIRCUIT_KEY = 'openrouter:circuit-open';

    public function __construct(
        private readonly OpenRouterRequestPolicy $requests,
        private readonly OpenRouterResponseDecoder $responses
    ) {}

    public function chat(
        string $model,
        array $messages,
        float $temperature,
        int $maxTokens,
        ?string $requestIdentity = null,
        ?callable $landImmediately = null,
        ?callable $onPartial = null,
        bool $allowWebSearch = false,
        ?string $reasoningEffort = null,
        ?callable $formatReply = null,
        ?array $responseFormat = null,
        bool $interactive = false
    ): array {
        $apiKey = (string) config('openrouter.api_key');
        if ($apiKey === '' || $model === '') {
            throw new AiProviderUnavailableException(
                false,
                'AI service is not configured.',
                providerCode: 'not_configured'
            );
        }

        $payload = $this->requests->payload(
            $model, $messages, $temperature, $maxTokens,
            $requestIdentity, $allowWebSearch, $onPartial !== null,
            $reasoningEffort, $responseFormat, $interactive
        );
        if ($formatReply !== null && $onPartial !== null) {
            // Progress and the final answer pass through the same formatter,
            // so a learner never sees text that later changes shape.
            $onPartial = static fn (string $partial) => $onPartial($formatReply($partial));
        }

        if ($this->circuitIsOpen()) {
            throw new AiProviderUnavailableException(
                false,
                providerCode: 'configuration_circuit_open'
            );
        }

        if (! extension_loaded('curl')) {
            throw new AiProviderUnavailableException(
                false,
                'AI generation requires the cURL extension.',
                providerCode: 'transport_not_configured'
            );
        }

        $eventStream = $onPartial !== null ? new OpenRouterEventStream($onPartial, $model) : null;
        $completion = null;
        $transportStats = [];
        try {
            $request = Http::withToken($apiKey)
                ->acceptJson()
                // A 307/308 redirect must not replay a billable generation.
                ->withOptions([
                    'allow_redirects' => false,
                    'on_stats' => static function (TransferStats $stats) use (&$transportStats): void {
                        $handler = $stats->getHandlerStats();
                        $handlerError = $stats->getHandlerErrorData();
                        $transportStats = [
                            'curl_errno' => is_numeric($handlerError)
                                ? max(0, (int) $handlerError)
                                : 0,
                            'http_code' => max(0, (int) ($handler['http_code'] ?? 0)),
                            'total_time' => max(0, (float) ($handler['total_time'] ?? 0)),
                            'connect_time' => max(0, (float) ($handler['connect_time'] ?? 0)),
                            'starttransfer_time' => max(0, (float) ($handler['starttransfer_time'] ?? 0)),
                            'size_upload' => max(0, (float) ($handler['size_upload'] ?? 0)),
                            'size_download' => max(0, (float) ($handler['size_download'] ?? 0)),
                        ];
                    },
                ])
                ->withHeaders([
                    'HTTP-Referer' => (string) config('app.url'),
                    'X-Title' => (string) config('app.name', 'Rokn'),
                    'X-OpenRouter-Cache' => 'true',
                    'X-OpenRouter-Cache-TTL' => (string) max(
                        1,
                        min(86400, (int) config(
                            'openrouter.response_recovery_cache_ttl_seconds',
                            900
                        ))
                    ),
                ])
                ->connectTimeout(max(1, (int) config('openrouter.connect_timeout_seconds', 5)))
                // Keep the network budget below the worker timeout, leaving
                // time to land and settle the result after the response closes.
                ->timeout(max(5, min(
                    50,
                    (int) config('openrouter.timeout_seconds', 45)
                )));
            $request->setHandler($this->generationHandler($eventStream));
            $endpoint = (string) config('openrouter.endpoint');
            if ($eventStream) {
                $response = $request->post($endpoint, $payload);
            } else {
                try {
                    $completion = (new OpenRouterCompletion(app(Dispatcher::class), $request))->complete($payload, $model, $endpoint);
                    $response = $completion->raw ?? throw new AiProviderUnavailableException(false, outcomeUnknown: true);
                } catch (RequestException $rejection) {
                    $response = $rejection->response;
                }
            }
        } catch (ConnectionException $exception) {
            $this->logTransportFailure(
                $requestIdentity,
                $model,
                $payload,
                $eventStream,
                $transportStats
            );
            if (self::failedBeforeSending($transportStats)) {
                throw self::notSent($exception);
            }
            // A timeout may happen after the provider accepted and billed the
            // request. Do not issue a blind second paid call.
            throw new AiProviderUnavailableException(
                false,
                previous: $exception,
                outcomeUnknown: true
            );
        } catch (AiProviderUnavailableException $exception) {
            $this->logTransportFailure(
                $requestIdentity,
                $model,
                $payload,
                $eventStream,
                $transportStats
            );
            if (
                $exception->outcomeUnknown
                && ! ($eventStream?->receivedFragments() ?? false)
                && self::failedBeforeSending($transportStats)
            ) {
                throw self::notSent($exception);
            }
            throw $exception;
        } finally {
            $eventStream?->flush();
        }

        if (! $response->successful()) {
            $failureAnnotations = $response->json('error.metadata.file_annotations');
            if (! is_array($failureAnnotations)) {
                $failureAnnotations = [];
            }
            $providerCode = trim((string) $response->json('error.code'));
            $providerCode = $providerCode !== ''
                ? substr($providerCode, 0, 80)
                : (string) $response->status();
            Log::warning('OpenRouter rejected a generation request.', [
                'status' => $response->status(),
                'provider_code' => $providerCode,
                'model' => $model,
            ]);
            // OpenRouter also answers 403 when moderation flags one request's
            // input. That rejects this learner's request only; key-level 403s
            // (permissions, key budget) still pause every caller.
            $inputFlagged = $response->status() === 403
                && is_array($response->json('error.metadata.reasons'));
            if ($inputFlagged) {
                $providerCode = 'input_flagged';
            } elseif ($response->status() === 402) {
                $this->openCircuit(
                    'billing',
                    max(60, (int) config('openrouter.billing_circuit_open_seconds', 900))
                );
            } elseif (in_array($response->status(), [401, 403], true)) {
                $this->openCircuit(
                    'authentication',
                    max(60, (int) config('openrouter.billing_circuit_open_seconds', 900))
                );
            }
            throw new AiProviderUnavailableException(
                in_array($response->status(), [408, 429], true) || $response->serverError(),
                fileAnnotations: $failureAnnotations,
                // A complete non-2xx response is a known rejected request.
                // Only a connection/stream interruption after acceptance has
                // an unknown billable outcome and must not be replayed.
                outcomeUnknown: false,
                providerStatus: $response->status(),
                providerCode: $providerCode
            );
        }

        $isEventStream = str_contains(
            strtolower((string) $response->header('Content-Type')),
            'text/event-stream'
        );
        if ($eventStream !== null && $isEventStream) {
            // Buffered responses (including Laravel HTTP fakes) use the same
            // decoder. Live cURL responses have already delivered each frame.
            try {
                if (! $eventStream->receivedFragments()) {
                    $eventStream->readBuffered($response->body());
                }
                $body = $eventStream->finish();
            } catch (AiProviderUnavailableException $exception) {
                $this->logTransportFailure(
                    $requestIdentity,
                    $model,
                    $payload,
                    $eventStream,
                    $transportStats
                );
                throw $exception;
            } finally {
                $eventStream->flush();
            }
        } else {
            $body = $response->json();
        }
        if ($formatReply !== null && data_get($body, 'choices.0.finish_reason') === 'length') {
            // The final sentence may be cut mid-word. Keep the existing partial
            // recovery and cost reconciliation; never land it as a complete reply.
            Log::warning('Coach reply reached the output limit.', [
                'provider_code' => 'output_limit_reached',
                'provider_request_id' => data_get($body, 'id') ?: $response->header('X-Generation-Id'),
                'model' => $model,
                'max_tokens' => $payload['max_tokens'] ?? null,
                'completion_tokens' => data_get($body, 'usage.completion_tokens'),
                'reasoning_tokens' => data_get($body, 'usage.completion_tokens_details.reasoning_tokens'),
            ]);
            throw new AiProviderUnavailableException(
                false, 'Coach reply reached the output limit.', outcomeUnknown: true, providerCode: 'output_limit_reached'
            );
        }
        $result = $this->responses->decode(
            $body, $model,
            $response->header('X-Generation-Id'),
            $response->header('X-OpenRouter-Cache-Status'),
            $completion
        );
        $this->recordSuccess();
        if ($formatReply !== null) {
            // Format before landing: every stored, settled and replayed copy
            // of this paid result is the same learner-facing text.
            $result['message'] = (string) $formatReply((string) $result['message']);
        }

        // Land at the provider boundary before returning through formatting,
        // settlement and learner-facing layers. The caller repeats the same
        // idempotent landing as a defensive check.
        if ($landImmediately !== null) {
            $landImmediately($result);
        }

        return $result;
    }

    private function generationHandler(?OpenRouterEventStream $stream): callable
    {
        return $stream === null
            ? new CurlHandler(['handle_factory' => new OpenRouterCurlFactory])
            : new OpenRouterStreamTransport($stream);
    }

    /**
     * cURL failed while resolving, connecting or negotiating TLS, before any
     * request byte left this host, so no generation can exist to be billed.
     * A refused connect can surface as a connect timeout (errno 28), so the
     * missing TCP connection, not the error number, is the evidence.
     *
     * @param  array<string,int|float>  $transportStats
     */
    private static function failedBeforeSending(array $transportStats): bool
    {
        $errno = (int) ($transportStats['curl_errno'] ?? 0);
        if ($errno === 0 || (float) ($transportStats['size_upload'] ?? 0) > 0) {
            return false;
        }

        return (float) ($transportStats['connect_time'] ?? 0) <= 0
            || $errno === CURLE_SSL_CONNECT_ERROR;
    }

    private static function notSent(Throwable $previous): AiProviderUnavailableException
    {
        return new AiProviderUnavailableException(
            true,
            previous: $previous,
            outcomeUnknown: false,
            providerCode: 'transport_not_sent'
        );
    }

    /** @param array<string,mixed> $payload @param array<string,int|float> $transportStats */
    private function logTransportFailure(
        ?string $requestIdentity,
        string $model,
        array $payload,
        ?OpenRouterEventStream $eventStream,
        array $transportStats
    ): void {
        $requestId = preg_replace(
            '/[^A-Za-z0-9._:-]/',
            '_',
            trim((string) $requestIdentity)
        );
        $stream = $eventStream?->diagnostics() ?? [
            'received_fragments' => false,
            'visible_chars' => 0,
            'generation_id' => null,
        ];
        Log::warning('OpenRouter generation transport failed.', [
            'request_id' => $requestId !== '' ? substr((string) $requestId, 0, 128) : null,
            'model' => substr($model, 0, 128),
            'stream' => $eventStream !== null,
            'max_tokens' => max(0, (int) ($payload['max_tokens'] ?? 0)),
            'curl_errno' => max(0, (int) ($transportStats['curl_errno'] ?? 0)),
            'http_code' => max(0, (int) ($transportStats['http_code'] ?? 0)),
            'total_time' => max(0, (float) ($transportStats['total_time'] ?? 0)),
            'starttransfer_time' => max(0, (float) ($transportStats['starttransfer_time'] ?? 0)),
            'size_download' => max(0, (float) ($transportStats['size_download'] ?? 0)),
            'received_fragments' => (bool) $stream['received_fragments'],
            'visible_chars' => max(0, (int) $stream['visible_chars']),
            'generation_id' => $stream['generation_id'],
        ]);
    }

    private function circuitIsOpen(): bool
    {
        try {
            return Cache::has(self::CIRCUIT_KEY);
        } catch (Throwable) {
            // Cache failure is already visible in operational health. It must
            // not turn an otherwise usable AI provider into a false outage.
            return false;
        }
    }

    private function openCircuit(string $reason, int $seconds): void
    {
        try {
            Cache::put(
                self::CIRCUIT_KEY,
                ['reason' => $reason, 'opened_at' => now()->toIso8601String()],
                now()->addSeconds(max(60, $seconds))
            );
        } catch (Throwable $exception) {
            Log::warning('OpenRouter circuit could not be opened.', [
                'reason' => $reason,
                'exception' => $exception::class,
            ]);
        }
    }

    private function recordSuccess(): void
    {
        try {
            Cache::forget(self::CIRCUIT_KEY);
        } catch (Throwable) {
            // Successful student output is never failed by monitoring state.
        }
    }
}
