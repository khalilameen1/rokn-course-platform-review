<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_events', function (Blueprint $table): void {
            $table->timestamp('posthog_accepted_at')->nullable();
            $table->index(['source', 'posthog_accepted_at', 'id'], 'product_events_posthog_pending');
        });
    }

    public function down(): void
    {
        Schema::table('product_events', function (Blueprint $table): void {
            $table->dropIndex('product_events_posthog_pending');
            $table->dropColumn('posthog_accepted_at');
        });
    }
};
