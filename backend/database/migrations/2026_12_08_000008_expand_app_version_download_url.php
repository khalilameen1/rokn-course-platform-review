<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_versions', function (Blueprint $table): void {
            $table->string('download_url', 2048)->nullable()->change();
        });
    }

    public function down(): void
    {
        $length = DB::getDriverName() === 'sqlite' ? 'length' : 'char_length';
        if (DB::table('app_versions')->whereRaw("$length(download_url) > 255")->exists()) {
            throw new RuntimeException('Shorten release download URLs to 255 characters before rolling back.');
        }
        Schema::table('app_versions', function (Blueprint $table): void {
            $table->string('download_url', 255)->nullable()->change();
        });
    }
};
