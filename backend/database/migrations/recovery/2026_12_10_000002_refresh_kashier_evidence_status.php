<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Replay the same frozen projection as the original index migration.
        $backfill = require __DIR__.'/2026_12_06_000001_index_kashier_evidence_status.php';
        $backfill->up();
    }

    public function down(): void
    {
        // The derived status can be rebuilt from the evidence.
    }
};
