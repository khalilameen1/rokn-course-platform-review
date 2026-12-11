<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\AiProviderUnavailableException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpClient\Chunk\ServerSentEvent;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OpenRouterStreamTransport
{
    public function __construct(
        private readonly OpenRouterEventStream $decoder,
        private readonly HttpClientInterface $client = new CurlHttpClient,
    ) {}

    /** Laravel retains its request middleware. Only the paid streaming POST uses the event-source transport. */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $client = new EventSourceHttpClient(new OpenRouterStreamBody($this->client));
        $started = hrtime(true);
        $connectLimit = (float) $options['connect_timeout'];
        $deadline = (float) $options['timeout'];
        $connectExpired = false;
        $stream = $client->request('POST', (string) $request->getUri(), [
            'headers' => $request->getHeaders(),
            'body' => (string) $request->getBody(),
            'buffer' => false,
            'max_redirects' => 0,
            'max_duration' => $deadline,
            'timeout' => $deadline,
            'on_progress' => static function (int $received, int $total, array $info) use ($started, $connectLimit, &$connectExpired): void {
                if (($info['connect_time'] ?? 0) == 0 && ($info['http_code'] ?? 0) == 0
                    && ($info['size_upload'] ?? 0) == 0 && (hrtime(true) - $started) / 1e9 >= $connectLimit) {
                    $connectExpired = true;
                    throw new \RuntimeException('Connection deadline exceeded.');
                }
            },
        ]);

        $status = 0;
        $headers = [];
        $eventStream = false;
        $body = '';
        $errno = 0;
        $response = null;
        try {
            foreach ($client->stream($stream) as $chunk) {
                if ($chunk->isTimeout()) {
                    $errno = CURLE_OPERATION_TIMEDOUT;
                    $chunk->getContent();
                }
                if ($chunk->getInformationalStatus() !== null) {
                    continue;
                }
                if ($chunk->isFirst()) {
                    $status = $stream->getStatusCode();
                    $headers = $stream->getHeaders(false);
                    $this->decoder->captureGenerationId($headers['x-generation-id'][0] ?? '');
                    $eventStream = str_starts_with(strtolower($headers['content-type'][0] ?? ''), 'text/event-stream');
                    if ($status >= 300) {
                        break;
                    }
                    continue;
                }
                if ($chunk->isLast()) {
                    break;
                }
                if ($eventStream) {
                    $this->decoder->accept($chunk instanceof ServerSentEvent ? $chunk : new ServerSentEvent($chunk->getContent()));
                    if ($this->decoder->completed()) {
                        break;
                    }
                } else {
                    $body .= $chunk->getContent();
                    $this->decoder->rejectJsonError($body);
                }
            }
            $response = new Response($status, $headers, $body);

            return Create::promiseFor($response);
        } catch (TransportExceptionInterface $exception) {
            $error = strtolower($exception->getMessage());
            // Symfony exposes transfer timings and a transport error, but not curl_multi_info_read's result.
            $errno = match (true) {
                $connectExpired, $exception instanceof TimeoutExceptionInterface,
                str_contains($error, 'timed out'), str_contains($error, 'timeout') => CURLE_OPERATION_TIMEDOUT,
                str_contains($error, 'could not resolve host'), str_contains($error, 'could not resolve proxy') => CURLE_COULDNT_RESOLVE_HOST,
                str_contains($error, 'failed to connect'), str_contains($error, "couldn't connect"), str_contains($error, 'connection refused') => CURLE_COULDNT_CONNECT,
                default => $errno,
            };
            throw new AiProviderUnavailableException(false, 'AI provider stream was interrupted.', previous: $exception, outcomeUnknown: true);
        } finally {
            $info = $stream->getInfo();
            $stream->cancel();
            if (isset($options['on_stats'])) {
                $elapsed = (hrtime(true) - $started) / 1e9;
                $info['total_time'] = max($elapsed, (float) ($info['total_time'] ?? 0));
                $options['on_stats'](new TransferStats($request, $response, $elapsed, $errno, $info));
            }
        }
    }
}
