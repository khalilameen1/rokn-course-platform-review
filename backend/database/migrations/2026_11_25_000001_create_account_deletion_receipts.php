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
        if (! Schema::hasTable('account_deletion_receipts')) {
            Schema::create('account_deletion_receipts', function (Blueprint $table): void {
                $table->id();
                $table->char('token_digest', 64);
                $table->timestamp('expires_at');
            });
        }

        if (! Schema::hasIndex('account_deletion_receipts', ['token_digest'], 'unique')) {
            Schema::table('account_deletion_receipts', function (Blueprint $table): void {
                $table->unique('token_digest');
            });
        }

        if (! Schema::hasIndex('account_deletion_receipts', ['expires_at'])) {
            Schema::table('account_deletion_receipts', function (Blueprint $table): void {
                $table->index('expires_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletion_receipts');
    }
};
