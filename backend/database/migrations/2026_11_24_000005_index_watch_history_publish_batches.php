<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watching_logs', function (Blueprint $table): void {
            // The post-publish job finds viewers by course, then scans by user cursor.
            $table->index(['course_id', 'user_id'], 'watching_logs_course_user_index');
        });
    }

    public function down(): void
    {
        Schema::table('watching_logs', function (Blueprint $table): void {
            $table->dropIndex('watching_logs_course_user_index');
        });
    }
};
