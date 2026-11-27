<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lesson_watch_evidence', function (Blueprint $table): void {
            $table->json('watched_ranges')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lesson_watch_evidence', fn (Blueprint $table) => $table->dropColumn('watched_ranges'));
    }
};
