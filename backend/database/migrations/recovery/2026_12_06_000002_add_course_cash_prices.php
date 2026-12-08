<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::whenTableDoesntHaveColumn('course_access_plans', 'price_egp', fn (Blueprint $table) => $table->decimal('price_egp', 10, 2)->nullable());
        Schema::whenTableDoesntHaveColumn('settings', 'reward_coin_piastres', fn (Blueprint $table) => $table->unsignedInteger('reward_coin_piastres')->default(0));
        Schema::whenTableDoesntHaveColumn('settings', 'reward_discount_percent', fn (Blueprint $table) => $table->unsignedTinyInteger('reward_discount_percent')->default(0));
    }

    public function down(): void
    {
        Schema::whenTableHasColumn('settings', 'reward_discount_percent', fn (Blueprint $table) => $table->dropColumn('reward_discount_percent'));
        Schema::whenTableHasColumn('settings', 'reward_coin_piastres', fn (Blueprint $table) => $table->dropColumn('reward_coin_piastres'));
        Schema::whenTableHasColumn('course_access_plans', 'price_egp', fn (Blueprint $table) => $table->dropColumn('price_egp'));
    }
};
