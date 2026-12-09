<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ProductEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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

        $events = ProductEvent::query()->trustedTransitions()
            ->where(function (Builder $query): void {
                $query->where('source', ProductEvent::SOURCE_SERVER)
                    ->orWhere(fn (Builder $client) => $client
                        ->whereIn('source', config('product_events.sources'))
                        ->whereIn('event_name', array_diff(config('product_events.allowed'), [
                            'project_submitted', 'project_passed', 'certificate_issued', 'grant_claimed', 'module_completed',
                        ])));
            })
            ->whereNotNull('actor_key')
            ->whereNull('posthog_accepted_at')
            ->orderBy('id')->limit(500)->get();
        if ($events->isEmpty()) {
            return;
        }

        $cutoff = now()->subDay();
        [$historical, $live] = $events->partition(fn (ProductEvent $event): bool => $event->occurred_at->lt($cutoff));
        foreach ([[$live, false], [$historical, true]] as [$group, $historicalMigration]) {
            if ($group->isNotEmpty()) {
                $this->sendBatch($group, $host, $token, $historicalMigration);
            }
        }
    }

    /** @param Collection<int, ProductEvent> $events */
    private function sendBatch(Collection $events, string $host, string $token, bool $historicalMigration): void
    {
        $batch = $events->map(static fn (ProductEvent $event): array => [
            'event' => $event->event_name,
            'uuid' => $event->event_id,
            'timestamp' => $event->occurred_at->utc()->toIso8601String(),
            'properties' => array_filter([
                'distinct_id' => $event->actor_key,
                '$process_person_profile' => false,
                'source' => $event->source,
                'screen' => $event->screen_key,
                'campaign' => $event->campaign_key,
                'course_id' => $event->course_id,
                'module_id' => $event->module_id,
                'lesson_id' => $event->lesson_id,
                'project_id' => $event->project_id,
                'milestone' => $event->milestone,
                'value' => $event->event_name === 'search_zero_results' && $event->value >= 0 && $event->value <= 200
                    ? $event->value : null,
            ], static fn ($value): bool => $value !== null),
        ]);

        // A lost acknowledgement must replay the same UUID, actor and timestamp.
        $response = Http::asJson()->withoutRedirecting()->connectTimeout(3)->timeout(15)
            ->post($host.'/batch/', [
                'api_key' => $token,
                'historical_migration' => $historicalMigration,
                'batch' => $batch->values()->all(),
            ]);
        if (! $response->successful() || ! in_array($response->json('status'), ['Ok', 1, '1'], true)
            || ! empty($response->json('quota_limited'))) {
            throw new RuntimeException('PostHog did not accept the journey batch (HTTP '.$response->status().').');
        }

        ProductEvent::query()->whereKey($events->modelKeys())
            ->whereNull('posthog_accepted_at')->update(['posthog_accepted_at' => now()]);
    }
}
