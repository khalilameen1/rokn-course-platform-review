<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('playback_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('last_resume_observed_at_ms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('playback_sessions', fn (Blueprint $table) => $table->dropColumn('last_resume_observed_at_ms'));
    }
};
