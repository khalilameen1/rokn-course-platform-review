<?php

use App\Services\BunnyConfiguration;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

// The browser fixture runs the real allocator, claim signing and attachment transaction.
// Only the Stream library's two remote responses and the browser's TUS transport are simulated.
config(['bunny.stream_api_key' => 'browser-fixture-only', 'bunny.library_id' => '7711']);
app()->instance(BunnyConfiguration::class, new class extends BunnyConfiguration
{
    public function isEnabled(): bool
    {
        return true;
    }
});
Http::preventStrayRequests();
Http::fake([
    'https://video.bunnycdn.com/library/7711/videos' => fn (Request $request) => Http::response(['guid' => (string) Str::uuid(), 'title' => $request['title']]),
    'https://video.bunnycdn.com/library/7711/videos/*' => fn (Request $request) => Http::response(['guid' => basename($request->url()), 'videoLibraryId' => 7711, 'storageSize' => 4, 'status' => 3]),
]);
