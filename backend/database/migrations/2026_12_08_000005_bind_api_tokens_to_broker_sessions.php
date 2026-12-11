<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table(config('multiple-tokens-auth.table', 'api_tokens'), function (Blueprint $table): void {
            $table->char('broker_session', 64)->nullable()->index();
        });
        Schema::create('student_broker_sessions', function (Blueprint $table): void {
            $table->char('session_key', 64)->primary();
            $table->boolean('revoked')->default(false);
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_broker_sessions');
        Schema::table(config('multiple-tokens-auth.table', 'api_tokens'), function (Blueprint $table): void {
            $table->dropIndex(['broker_session']);
            $table->dropColumn('broker_session');
        });
    }
};
