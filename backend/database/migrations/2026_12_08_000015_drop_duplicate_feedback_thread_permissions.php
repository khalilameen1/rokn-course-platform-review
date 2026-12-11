<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_feedback_threads', function (Blueprint $table): void {
            $table->dropColumn(['feedback_level', 'can_reply']);
        });
    }

    public function down(): void
    {
        Schema::table('project_feedback_threads', function (Blueprint $table): void {
            $table->string('feedback_level', 24)->default('report');
            $table->boolean('can_reply')->default(false);
        });
    }
};
