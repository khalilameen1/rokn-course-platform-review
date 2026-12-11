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
        $tokenTable = config('multiple-tokens-auth.table', 'api_tokens');
        if (! Schema::hasColumn($tokenTable, 'broker_session')) {
            Schema::table($tokenTable, fn (Blueprint $table) => $table->char('broker_session', 64)->nullable());
        }
        if (! Schema::hasIndex($tokenTable, ['broker_session'])) {
            Schema::table($tokenTable, fn (Blueprint $table) => $table->index('broker_session'));
        }

        if (! Schema::hasTable('student_broker_sessions')) {
            Schema::create('student_broker_sessions', function (Blueprint $table): void {
                $table->char('session_key', 64)->primary();
                $table->boolean('revoked')->default(false);
                $table->timestamp('expires_at')->index();
            });
        }
        if (! Schema::hasIndex('student_broker_sessions', ['expires_at'])) {
            Schema::table('student_broker_sessions', fn (Blueprint $table) => $table->index('expires_at'));
        }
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
