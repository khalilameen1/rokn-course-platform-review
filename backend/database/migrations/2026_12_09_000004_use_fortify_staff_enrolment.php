<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['admin_totp_secret', 'admin_totp_confirmed_at', 'admin_totp_last_used_step', 'admin_mfa_backup_codes']);
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->unsignedBigInteger('two_factor_last_used_step')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_used_step']);
            $table->text('admin_totp_secret')->nullable();
            $table->text('admin_mfa_backup_codes')->nullable();
            $table->timestamp('admin_totp_confirmed_at')->nullable();
            $table->unsignedBigInteger('admin_totp_last_used_step')->nullable();
        });
    }
};
