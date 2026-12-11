<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CatalogueSearchDocument;
use App\Models\Course;
use Illuminate\Support\Facades\Cache;
use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use RuntimeException;

final class CatalogueSearchIndex
{
    private const LIMIT = 250;

    private function checkpoint(): string
    {
        return 'catalogue:meilisearch:'.hash('sha256', config('scout.meilisearch.host').'|'.(new CatalogueSearchDocument)->searchableAs());
    }

    /** Null delegates a stale, unavailable or overly broad index query to the authoritative database. */
    public function matches(string $query, array $tokens, int $revision): ?array
    {
        if (config('scout.driver') !== 'meilisearch' || $query === '' || mb_strlen($query) > 48) {
            return null;
        }
        try {
            if (Cache::get($this->checkpoint()) !== $revision) {
                return null;
            }
            $literal = json_encode($query, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $filter = "terms CONTAINS {$literal} OR related CONTAINS {$literal}";
            if (count($tokens) > 0) {
                $filter .= ' OR ('.implode(' AND ', array_map(static fn (string $word): string =>
                    'terms CONTAINS '.json_encode($word, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $tokens)).')';
            }
            $result = CatalogueSearchDocument::search('')->options([
                'filter' => $filter, 'attributesToRetrieve' => ['id'], 'limit' => self::LIMIT + 1,
            ])->raw();
            $hits = $result['hits'] ?? null;
            if (!is_array($hits) || count($hits) > self::LIMIT || Cache::get($this->checkpoint()) !== $revision) {
                return null;
            }

            return array_map('intval', array_column($hits, 'id'));
        } catch (\Exception $exception) {
            report($exception);

            return null;
        }
    }

    public function sync(CourseCatalogueQueryService $catalogue, Client $client): void
    {
        if (config('scout.driver') !== 'meilisearch') {
            throw new RuntimeException('Configure SCOUT_DRIVER=meilisearch before importing the course catalogue.');
        }
        $key = $this->checkpoint();
        Cache::lock($key.':sync', 3600)->get(function () use ($key, $catalogue, $client): void {
            $revision = $catalogue->revision();
            $index = $client->index((new CatalogueSearchDocument)->searchableAs());
            if (Cache::get($key) === $revision) {
                try {
                    $index->fetchInfo();

                    return;
                } catch (ApiException $exception) {
                    if ($exception->errorCode !== 'index_not_found') {
                        throw $exception;
                    }
                }
            }
            Cache::forget($key);
            $wait = static function (array $task) use ($client): void {
                $result = $client->waitForTask($task['taskUid'], 90000, 100);
                if (($result['status'] ?? null) !== 'succeeded') {
                    throw new RuntimeException('Course search index task failed: '.($result['error']['code'] ?? 'unknown'));
                }
            };
            $wait($index->updateSettings([
                'filterableAttributes' => ['terms', 'related'], 'displayedAttributes' => ['id'],
            ]));
            // Check support before allowing an empty result to become authoritative.
            $index->rawSearch('', ['filter' => 'terms CONTAINS "rokn"', 'limit' => 0]);
            $wait($index->deleteAllDocuments());
            $catalogue->constrainPublic(Course::query())
                ->with(['classifications', 'teacher' => fn ($q) => $q->scopes('visibleCourseTeacher'),
                    'teachers' => fn ($q) => $q->where('users.active', true)])
                ->chunkById(200, function ($courses) use ($index, $wait): void {
                    $wait($index->addDocuments($courses->map(CatalogueSearchDocument::fromCourse(...))->values()->all(), 'id'));
                });
            if ($catalogue->revision() === $revision) {
                Cache::forever($key, $revision);
            }
        });
    }
}
