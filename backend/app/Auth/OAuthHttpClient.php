<?php

declare(strict_types=1);

namespace App\Auth;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

final class OAuthHttpClient
{
    /** Route provider SDK requests through the application's HTTP transport. */
    public static function make(int $timeout, int $attempts = 1): Client
    {
        $transport = static function (RequestInterface $request) use ($timeout, $attempts) {
            $http = Http::withHeaders($request->getHeaders())->timeout($timeout);
            if ($attempts > 1) {
                $http->retry($attempts, 150, throw: false);
            }

            $response = $http->send($request->getMethod(), (string) $request->getUri(), [
                'body' => (string) $request->getBody(),
                'allow_redirects' => false,
            ]);

            return Create::promiseFor($response->toPsrResponse());
        };

        return new Client(['handler' => HandlerStack::create($transport)]);
    }
}
