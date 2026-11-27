<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'portfolio_items_temporary_draft_expiry_index';

    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasColumn('portfolio_items', 'is_temporary_draft')) {
            // Older rows do not record whether they had been finalized before an edit.
            Schema::table('portfolio_items', function (Blueprint $table): void {
                $table->boolean('is_temporary_draft')->default(false);
            });
        }

        if (! Schema::hasIndex('portfolio_items', self::INDEX)) {
            Schema::table('portfolio_items', function (Blueprint $table): void {
                $table->index(['is_temporary_draft', 'deletion_started_at', 'updated_at'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('portfolio_items', self::INDEX)) {
            Schema::table('portfolio_items', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }

        if (Schema::hasColumn('portfolio_items', 'is_temporary_draft')) {
            Schema::table('portfolio_items', fn (Blueprint $table) => $table->dropColumn('is_temporary_draft'));
        }
    }
};
