<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\AiProviderUnavailableException;
use Closure;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Gateway\OpenRouter\OpenRouterGateway;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Providers\OpenRouterProvider;
use Laravel\Ai\Providers\Provider;
use Psr\Http\Message\RequestInterface;

/** A single paid generation using the SDK's OpenRouter completion contract. */
final class OpenRouterCompletion extends OpenRouterGateway
{
    public function __construct(Dispatcher $events, private readonly PendingRequest $http)
    {
        parent::__construct($events);
    }

    public function complete(array $payload, string $model, string $endpoint): StepResponse
    {
        $provider = new OpenRouterProvider(['name' => 'openrouter', 'driver' => 'openrouter'], $this->events);
        $this->http->baseUrl($endpoint)->afterResponse(static function (Response $response): void {
            if (! $response->successful()) {
                throw new RequestException($response);
            }
            if (! is_array($response->json())) {
                throw new AiProviderUnavailableException(false, 'AI provider returned an unreadable completion.', outcomeUnknown: true);
            }
        })->withRequestMiddleware(
            static fn (RequestInterface $request) => $request->withUri(new Uri($endpoint))
        );

        return $this->generateTextStep($provider, $model, null, [], [], null,
            new TextGenerationOptions(providerOptions: $payload), null, new StepContext);
    }

    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        return $this->http;
    }

    /** Only the worker can decide whether another paid request is safe. */
    protected function withErrorHandling(string $providerName, Closure $callback): mixed
    {
        return $callback();
    }

    protected function encodeBody(array $body): string
    {
        if (isset($body['models'])) {
            unset($body['model']);
        }

        return parent::encodeBody($body);
    }

    protected function parseTextResponse(array $data, Provider $provider, bool $structured): StepResponse
    {
        $content = $data['choices'][0]['message']['content'] ?? '';
        if (is_array($content)) {
            $data['choices'][0]['message']['content'] = implode("\n", array_filter(
                array_map(trim(...), OpenRouterTextParts::visible($content)),
                static fn (string $line): bool => $line !== ''
            ));
        }

        return parent::parseTextResponse($data, $provider, $structured);
    }

    protected function validateTextResponse(array $data): void
    {
        if (! $data || isset($data['error'])) {
            throw new AiProviderUnavailableException(false, 'AI provider returned no completion.', outcomeUnknown: true);
        }
    }
}
