<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CatalogueSearchIndex;
use App\Services\CourseCatalogueQueryService;
use Illuminate\Console\Command;
use Meilisearch\Client;

final class IndexCourseCatalogue extends Command
{
    protected $signature = 'courses:index-catalogue';

    protected $description = 'Synchronize the public course catalogue with Meilisearch';

    public function handle(CatalogueSearchIndex $index, CourseCatalogueQueryService $catalogue, Client $client): int
    {
        $index->sync($catalogue, $client);

        return self::SUCCESS;
    }
}
