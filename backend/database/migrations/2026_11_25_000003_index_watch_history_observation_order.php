<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SECOND_ORDER = [
        'watching_logs_user_watched_index' => ['user_id', 'watched_at'],
        'watching_logs_user_course_watched_index' => ['user_id', 'course_id', 'watched_at'],
    ];

    // InnoDB and SQLite already include the primary key as a tie-breaker.
    private const OBSERVATION_ORDER = [
        'watching_logs_user_observation_index' => ['user_id', 'watched_at', 'resume_observed_at_ms'],
        'watching_logs_user_course_observation_index' => ['user_id', 'course_id', 'watched_at', 'resume_observed_at_ms'],
    ];

    public function up(): void
    {
        $this->replaceIndexes(self::SECOND_ORDER, self::OBSERVATION_ORDER);
    }

    public function down(): void
    {
        $this->replaceIndexes(self::OBSERVATION_ORDER, self::SECOND_ORDER);
    }

    private function replaceIndexes(array $previous, array $next): void
    {
        foreach ($next as $index => $columns) {
            if (! Schema::hasIndex('watching_logs', $index)) {
                Schema::table('watching_logs', fn (Blueprint $table) => $table->index($columns, $index));
            }
        }

        foreach (array_keys($previous) as $index) {
            if (Schema::hasIndex('watching_logs', $index)) {
                Schema::table('watching_logs', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }
    }
};
