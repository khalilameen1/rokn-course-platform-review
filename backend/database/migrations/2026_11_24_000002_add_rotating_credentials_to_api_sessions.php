<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((string) config('multiple-tokens-auth.table', 'api_tokens'), function (Blueprint $table): void {
            $table->timestamp('access_expires_at')->nullable();
            $table->unsignedInteger('refresh_generation')->nullable();
            $table->string('refresh_exchange_hash', 64)->nullable();
            $table->text('refresh_exchange_response')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table((string) config('multiple-tokens-auth.table', 'api_tokens'), fn (Blueprint $table) => $table->dropColumn([
            'access_expires_at', 'refresh_generation', 'refresh_exchange_hash', 'refresh_exchange_response',
        ]));
    }
};
