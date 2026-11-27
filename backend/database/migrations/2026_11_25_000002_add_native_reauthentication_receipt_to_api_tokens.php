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
        if (! Schema::hasColumn('api_tokens', 'reauthentication_attempt_hash')) {
            Schema::table('api_tokens', function (Blueprint $table): void {
                $table->char('reauthentication_attempt_hash', 64)->nullable();
            });
        }

        if (! Schema::hasColumn('api_tokens', 'reauthentication_response')) {
            Schema::table('api_tokens', function (Blueprint $table): void {
                $table->text('reauthentication_response')->nullable();
            });
        }

        if (! Schema::hasIndex('api_tokens', ['reauthentication_attempt_hash'], 'unique')) {
            Schema::table('api_tokens', function (Blueprint $table): void {
                $table->unique('reauthentication_attempt_hash');
            });
        }
    }

    public function down(): void
    {
        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->dropUnique(['reauthentication_attempt_hash']);
            $table->dropColumn(['reauthentication_attempt_hash', 'reauthentication_response']);
        });
    }
};
