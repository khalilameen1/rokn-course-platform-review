<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->string('name')->default('app');
            $table->text('abilities')->nullable();
        });
        DB::table('api_tokens')->whereNull('abilities')->update(['abilities' => '["*"]']);
    }

    public function down(): void
    {
        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->dropColumn(['name', 'abilities']);
        });
    }
};
