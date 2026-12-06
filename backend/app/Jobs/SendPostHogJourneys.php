<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ProductEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class SendPostHogJourneys implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 180;

    public int $timeout = 45;

    public function handle(): void
    {
        $host = rtrim((string) config('services.posthog.host'), '/');
        $token = (string) config('services.posthog.project_token');
        if ($host === '' || $token === '' || config('operations.disaster_recovery_mode')) {
            return;
        }

        $events = ProductEvent::query()
            ->where('source', ProductEvent::SOURCE_SERVER)
            ->whereIn('event_name', [...ProductEvent::CHECKOUT_TRANSITIONS, ...ProductEvent::LESSON_TRANSITIONS])
            ->whereNotNull('actor_key')
            ->whereNull('posthog_accepted_at')
            ->orderBy('id')->limit(500)->get();
        if ($events->isEmpty()) {
            return;
        }

        $batch = $events->map(static fn (ProductEvent $event): array => [
            'event' => $event->event_name,
            'uuid' => $event->event_id,
            'timestamp' => $event->occurred_at->utc()->toIso8601String(),
            'properties' => array_filter([
                'distinct_id' => $event->actor_key,
                '$process_person_profile' => false,
                'source' => $event->source,
                'course_id' => $event->course_id,
                'lesson_id' => $event->lesson_id,
            ], static fn ($value): bool => $value !== null),
        ]);

        // A lost acknowledgement must replay the same UUID, actor and timestamp.
        $response = Http::asJson()->withoutRedirecting()->connectTimeout(3)->timeout(15)
            ->post($host.'/batch/', [
                'api_key' => $token,
                'historical_migration' => $events->contains(fn (ProductEvent $event): bool => $event->occurred_at->lt(now()->subDay())),
                'batch' => $batch->all(),
            ]);
        if (! $response->successful() || ! in_array($response->json('status'), ['Ok', 1, '1'], true)
            || ! empty($response->json('quota_limited'))) {
            throw new RuntimeException('PostHog did not accept the journey batch (HTTP '.$response->status().').');
        }

        ProductEvent::query()->whereKey($events->modelKeys())
            ->whereNull('posthog_accepted_at')->update(['posthog_accepted_at' => now()]);
    }
}
