<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\CoachMessageLimits;
use App\Exceptions\AiProviderUnavailableException;
use Illuminate\Support\Facades\Log;
use JsonException;
use Symfony\Component\HttpClient\Chunk\ServerSentEvent;
use Throwable;

/** Incremental SSE decoding shared by live HTTP fragments and buffered responses. */
final class OpenRouterEventStream
{
    private string $content = '';

    private string $providerRequestId = '';

    private mixed $finishReason = null;

    private mixed $nativeFinishReason = null;

    private array $usage = [];

    private array $annotations = [];

    private int $lastEmittedLength = 0;

    private int $lastEmittedAt;

    private bool $completed = false;

    private bool $receivedFragments = false;

    private mixed $callback;

    public function __construct(callable $onPartial, private string $model)
    {
        $this->callback = $onPartial;
        $this->lastEmittedAt = hrtime(true);
    }

    public function accept(ServerSentEvent $event): void
    {
        $this->receivedFragments = true;
        if ($this->completed) {
            return;
        }
        $this->completed = $this->consumeSseEvent($event);
        if (! $this->completed) {
            $this->emitPartial();
        }
    }

    /** An already buffered HTTP response has no transport chunks to await. */
    public function readBuffered(string $body): void
    {
        foreach (preg_split('/(?:\r\n){2,}|\n{2,}|\r{2,}/', $body) as $frame) {
            if ($frame !== '') {
                $this->rejectJsonError($frame);
                $this->accept(new ServerSentEvent($frame));
            }
            if ($this->completed) {
                break;
            }
        }
    }

    public function completed(): bool
    {
        return $this->completed;
    }

    public function receivedFragments(): bool
    {
        return $this->receivedFragments;
    }

    public function rejectJsonError(string $body): void
    {
        try {
            $frame = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return; // An incomplete chunk is not a provider rejection.
        }
        if (self::isErrorEnvelope($frame)) {
            $this->throwProviderError($frame['error']);
        }
    }

    public static function isErrorEnvelope(mixed $frame): bool
    {
        $error = is_array($frame) ? ($frame['error'] ?? null) : null;

        return is_array($error) && ! array_key_exists('choices', $frame)
            && (is_string($error['code'] ?? null) || is_int($error['code'] ?? null))
            && trim((string) $error['code']) !== '' && is_string($error['message'] ?? null);
    }

    public function captureGenerationId(string $generationId): void
    {
        $generationId = trim($generationId);
        if ($generationId !== '' && $this->providerRequestId === '') {
            $this->providerRequestId = substr($generationId, 0, 255);
        }
    }

    /** @return array{received_fragments:bool,visible_chars:int,generation_id:?string} */
    public function diagnostics(): array
    {
        return [
            'received_fragments' => $this->receivedFragments,
            'visible_chars' => mb_strlen($this->content),
            'generation_id' => $this->providerRequestId !== ''
                ? $this->providerRequestId
                : null,
        ];
    }

    public function finish(): array
    {
        try {
            if (! $this->completed && ! filled($this->finishReason)) {
                throw new AiProviderUnavailableException(
                    false,
                    'AI provider stream ended before completion.',
                    outcomeUnknown: true
                );
            }

            return [
                'id' => $this->providerRequestId,
                'model' => $this->model,
                'choices' => [[
                    'message' => ['content' => $this->content, 'annotations' => $this->annotations],
                    'finish_reason' => $this->finishReason,
                    'native_finish_reason' => $this->nativeFinishReason,
                ]],
                'usage' => $this->usage,
            ];
        } finally {
            $this->flush();
        }
    }

    /** Save visible recovery text without marking a failed generation complete. */
    public function flush(): void
    {
        if (mb_strlen($this->content) > $this->lastEmittedLength) {
            $this->emitPartial(true);
        }
    }

    private function consumeSseEvent(ServerSentEvent $event): bool
    {
        $payload = $event->getData();
        // Ignore keepalives but let an explicitly empty provider payload fail JSON decoding.
        if ($payload === '' && ! preg_match('/(?:^|[\r\n])data:/', $event->getContent())) {
            return false;
        }

        if (trim($payload) === '[DONE]') {
            return true;
        }

        try {
            $frame = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new AiProviderUnavailableException(
                false,
                'AI provider returned a malformed stream.',
                previous: $exception,
                outcomeUnknown: true
            );
        }
        if (! is_array($frame)) {
            return false;
        }
        if (isset($frame['error'])) {
            $this->throwProviderError(is_array($frame['error']) ? $frame['error'] : []);
        }

        $this->providerRequestId = (string) ($frame['id'] ?? $this->providerRequestId);
        $this->model = (string) ($frame['model'] ?? $this->model);
        $delta = data_get($frame, 'choices.0.delta.content');
        $this->content .= $this->streamVisibleContent($delta);
        if (mb_strlen($this->content) > CoachMessageLimits::MAX_ANSWER_CHARACTERS) {
            throw new AiProviderUnavailableException(
                false,
                'AI provider stream exceeded the answer limit.',
                outcomeUnknown: true
            );
        }
        $this->finishReason = data_get($frame, 'choices.0.finish_reason', $this->finishReason);
        $this->nativeFinishReason = data_get(
            $frame,
            'choices.0.native_finish_reason',
            $this->nativeFinishReason
        );
        if (is_array($frame['usage'] ?? null)) {
            $this->usage = $frame['usage'];
        }
        $frameAnnotations = data_get($frame, 'choices.0.delta.annotations');
        if (! is_array($frameAnnotations)) {
            $frameAnnotations = data_get($frame, 'choices.0.message.annotations');
        }
        if (is_array($frameAnnotations) && $frameAnnotations !== []) {
            $this->annotations = array_values(array_merge($this->annotations, $frameAnnotations));
        }

        return false;
    }

    private function throwProviderError(array $error): never
    {
        $rawCode = trim((string) ($error['code'] ?? ''));
        $providerStatus = ctype_digit($rawCode) ? (int) $rawCode : null;
        $outcomeUnknown = $this->content !== '';
        throw new AiProviderUnavailableException(
            ! $outcomeUnknown && (
                in_array($providerStatus, [408, 429], true)
                || ($providerStatus !== null && $providerStatus >= 500)
            ),
            'AI provider stream returned an error.',
            fileAnnotations: is_array(data_get($error, 'metadata.file_annotations'))
                ? data_get($error, 'metadata.file_annotations') : [],
            outcomeUnknown: $outcomeUnknown,
            providerStatus: $providerStatus,
            providerCode: $rawCode !== '' ? substr($rawCode, 0, 80) : null
        );
    }

    private function streamVisibleContent(mixed $content): string
    {
        return implode('', OpenRouterTextParts::visible($content));
    }

    private function emitPartial(bool $force = false): void
    {
        if ($this->callback === null || $this->content === '') {
            return;
        }
        $length = mb_strlen($this->content);
        if ($length <= $this->lastEmittedLength) {
            return;
        }
        $now = hrtime(true);
        // Each emission is a database write per live learner. Time-throttle
        // progress (the AI SDK pattern) so a long answer costs about one
        // write per second, however fast the provider streams.
        if (
            ! $force
            && $this->lastEmittedLength > 0
            && $now - $this->lastEmittedAt < 1_000_000_000
        ) {
            return;
        }
        $partial = (string) preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',
            '',
            OpenRouterResponseDecoder::withoutReasoningPrefix($this->content, partial: true)
        );
        if ($partial === '') {
            return;
        }
        try {
            ($this->callback)($partial);
            $this->lastEmittedLength = $length;
            $this->lastEmittedAt = $now;
        } catch (Throwable $exception) {
            // A progress checkpoint is deliberately non-authoritative. Losing
            // it must not abort a paid provider call whose final result can
            // still be landed and settled safely.
            Log::warning('AI partial response checkpoint failed.', [
                'exception' => $exception::class,
            ]);
            $this->callback = null;
        }
    }
}
