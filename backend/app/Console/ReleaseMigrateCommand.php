<?php

declare(strict_types=1);

namespace App\Console;

use Illuminate\Database\Console\Migrations\MigrateCommand;

final class ReleaseMigrateCommand extends MigrateCommand
{
    protected function getMigrationPaths(): array
    {
        return self::withRecoveryCopies(parent::getMigrationPaths(), database_path('migrations'));
    }

    /** Laravel uses the basename as the migration ledger key on both fresh and upgraded installs. */
    public static function withRecoveryCopies(array $paths, string $directory): array
    {
        $directory = realpath($directory);
        if ($directory === false) {
            return $paths;
        }

        foreach ($paths as $index => $path) {
            $resolved = realpath($path);
            if ($resolved === $directory) {
                $paths[] = $directory.'/recovery';
            } elseif ($resolved !== false && dirname($resolved) === $directory) {
                $recovery = $directory.'/recovery/'.basename($resolved);
                if (is_file($recovery)) {
                    $paths[$index] = $recovery;
                }
            }
        }

        return $paths;
    }
}
