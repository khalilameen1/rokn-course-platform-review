<?php

namespace Tests\Support;

use App\Services\BunnyService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;

trait FakesBunnyStorage
{
    private function fakeStorageResponses(array $responses): MockHandler
    {
        $handler = new MockHandler($responses);
        $this->app->when(BunnyService::class)->needs(Client::class)
            ->give(fn () => new Client(['handler' => HandlerStack::create($handler)]));

        return $handler;
    }
}
