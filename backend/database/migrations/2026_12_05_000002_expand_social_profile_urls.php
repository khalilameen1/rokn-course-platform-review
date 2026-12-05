<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['facebook_url', 'youtube_url', 'instagram_url', 'tiktok_url', 'telegram_url', 'whatsapp_url'];

    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // Six long utf8mb4 VARCHARs could exceed MySQL's combined row size.
        Schema::table('design_settings', function (Blueprint $table): void {
            foreach (self::COLUMNS as $column) {
                $table->text($column)->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            return;
        }

        $oversized = DB::table('design_settings');
        foreach (self::COLUMNS as $column) {
            $oversized->orWhereRaw($driver === 'sqlsrv' ? "DATALENGTH($column) > 510" : "CHAR_LENGTH($column) > 255");
        }
        if ($oversized->exists()) {
            throw new RuntimeException('Cannot shorten social profile columns while a link exceeds the original capacity.');
        }

        Schema::table('design_settings', function (Blueprint $table): void {
            foreach (self::COLUMNS as $column) {
                $table->string($column, 255)->nullable()->change();
            }
        });
    }
};
