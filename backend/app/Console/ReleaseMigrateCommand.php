<?php

declare(strict_types=1);

namespace App\Console;

use App\Services\ProductSchemaReadiness;
use Illuminate\Database\Console\Migrations\MigrateCommand;

final class ReleaseMigrateCommand extends MigrateCommand
{
    protected function getMigrationPaths(): array
    {
        if ($this->option('path')) {
            return ProductSchemaReadiness::withRecoveryCopies(parent::getMigrationPaths(), database_path('migrations'));
        }

        return app(ProductSchemaReadiness::class)->releaseMigrationPaths($this->migrator);
    }
}
