<?php

declare(strict_types=1);

namespace App\Services;

use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Some OpenRouter gateways end a stream with a bare JSON error and keep the socket open. */
final class OpenRouterStreamBody implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $lineStart = true;
        $candidate = null;

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use (&$lineStart, &$candidate) {
            if ($chunk->isTimeout()) {
                yield $chunk;

                return;
            }
            if ($chunk->isFirst() && ! str_starts_with(strtolower($context->getHeaders()['content-type'][0] ?? ''), 'text/event-stream')) {
                $context->passthru();
                yield $chunk;

                return;
            }
            if ($chunk->isFirst() || $chunk->isLast() || $chunk->getInformationalStatus() !== null) {
                if ($chunk->isLast() && $candidate !== null) {
                    yield $context->createChunk($candidate);
                }
                yield $chunk;

                return;
            }

            $bytes = $chunk->getContent();
            if ($candidate === null) {
                $pattern = $lineStart ? '/(?:^|(?<=[\r\n]))[ \t]*\{/' : '/(?<=[\r\n])[ \t]*\{/';
                if (! preg_match($pattern, $bytes, $start, PREG_OFFSET_CAPTURE)) {
                    $lineStart = str_ends_with($bytes, "\n") || str_ends_with($bytes, "\r");
                    yield $chunk;

                    return;
                }
                $offset = $start[0][1];
                if ($offset > 0) {
                    yield $context->createChunk(substr($bytes, 0, $offset));
                }
                $candidate = '';
                $bytes = substr($bytes, $offset);
            }
            $candidate .= $bytes;
            $json = json_decode($candidate, true);
            if (OpenRouterEventStream::isErrorEnvelope($json)) {
                yield $context->createChunk('data: '.json_encode($json, JSON_THROW_ON_ERROR)."\n\n");
                $candidate = null;
                $lineStart = true;
            } elseif (json_last_error() === JSON_ERROR_NONE || preg_match('/[\r\n](?:data|event|id|retry):/', $candidate)) {
                $lineStart = str_ends_with($candidate, "\n") || str_ends_with($candidate, "\r");
                yield $context->createChunk($candidate);
                $candidate = null;
            }
        });
    }
}
