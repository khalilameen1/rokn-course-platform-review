<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_events', function (Blueprint $table): void {
            // The sender walks pending rows in ID order across all eligible sources.
            $table->index(['posthog_accepted_at', 'id'], 'product_events_posthog_pending_order');
            $table->dropIndex('product_events_posthog_pending');
        });
    }

    public function down(): void
    {
        Schema::table('product_events', function (Blueprint $table): void {
            $table->index(['source', 'posthog_accepted_at', 'id'], 'product_events_posthog_pending');
            $table->dropIndex('product_events_posthog_pending_order');
        });
    }
};
