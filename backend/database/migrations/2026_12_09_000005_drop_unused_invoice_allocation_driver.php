<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operating_cost_pools', fn (Blueprint $table) => $table->dropColumn('allocation_driver'));
    }

    public function down(): void
    {
        Schema::table('operating_cost_pools', fn (Blueprint $table) => $table->string('allocation_driver', 32)->nullable());
    }
};
