<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('course_access_plans', function (Blueprint $table) {
            $table->decimal('price_egp', 10, 2)->nullable();
        });
        Schema::table('settings', function (Blueprint $table) {
            $table->unsignedInteger('reward_coin_piastres')->default(0);
            $table->unsignedTinyInteger('reward_discount_percent')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn(['reward_coin_piastres', 'reward_discount_percent']));
        Schema::table('course_access_plans', fn (Blueprint $table) => $table->dropColumn('price_egp'));
    }
};
