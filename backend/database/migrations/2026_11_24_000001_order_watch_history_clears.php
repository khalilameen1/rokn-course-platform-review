<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'watch_history_cleared_through_ms')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unsignedBigInteger('watch_history_cleared_through_ms')->nullable();
            });
        }
        if (! Schema::hasColumn('watching_logs', 'resume_observed_at_ms')) {
            Schema::table('watching_logs', function (Blueprint $table): void {
                $table->unsignedBigInteger('resume_observed_at_ms')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('watching_logs', 'resume_observed_at_ms')) {
            Schema::table('watching_logs', fn (Blueprint $table) => $table->dropColumn('resume_observed_at_ms'));
        }
        if (Schema::hasColumn('users', 'watch_history_cleared_through_ms')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('watch_history_cleared_through_ms'));
        }
    }
};
