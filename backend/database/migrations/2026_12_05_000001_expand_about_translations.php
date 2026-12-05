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
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table('abouts', function (Blueprint $table): void {
            $table->longText('about_ar')->change();
            $table->longText('about_en')->change();
        });
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        if (DB::table('abouts')->whereRaw('OCTET_LENGTH(about_ar) > 65535 OR OCTET_LENGTH(about_en) > 65535')->exists()) {
            throw new RuntimeException('Cannot shorten the About columns while a translation exceeds TEXT capacity.');
        }

        Schema::table('abouts', function (Blueprint $table): void {
            $table->text('about_ar')->change();
            $table->text('about_en')->change();
        });
    }
};
