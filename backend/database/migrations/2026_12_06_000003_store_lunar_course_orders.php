<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function upstream(string $file): Migration
    {
        $package = \Composer\InstalledVersions::getInstallPath('lunarphp/core');

        return require $package.'/database/migrations/'.$file.'.php';
    }

    public function up(): void
    {
        $prefix = config('lunar.database.table_prefix');
        $this->upstream('2021_08_17_142630_create_activity_log_table')->up();
        $this->upstream('2021_07_29_100000_create_channels_table')->up();
        $this->upstream('2021_07_29_100003_create_currencies_table')->up();
        $this->upstream('2022_03_11_100000_remove_formatting_columns_from_currencies_table')->up();
        $this->upstream('2025_06_18_100000_add_sync_prices_to_currencies_table')->up();
        DB::table($prefix.'channels')->insert(['handle' => 'course', 'name' => 'Courses', 'default' => true]);
        DB::table($prefix.'currencies')->insert([
            'code' => 'EGP', 'name' => 'Egyptian pound', 'exchange_rate' => 1, 'decimal_places' => 2,
            'enabled' => true, 'default' => true,
        ]);

        if (DB::getDriverName() === 'sqlite') {
            // SQLite retained the original storefront amounts when course orders were introduced.
            foreach (['sub_total', 'total'] as $name) {
                if (Schema::hasColumn('orders', $name)) {
                    Schema::table('orders', fn (Blueprint $table) => $table->renameColumn($name, 'storefront_'.$name));
                }
            }
        }

        // Keep the primary key referenced by receipts, enrolments, reversals and existing checkout URLs.
        Schema::table('orders', function (Blueprint $table) use ($prefix) {
            $table->foreignId('channel_id')->nullable()->constrained($prefix.'channels');
            $table->string('currency_code', 3)->default('EGP');
            $table->string('reference')->virtualAs('order_ref');
            $table->dateTime('placed_at')->nullable()->virtualAs('approved_at');
            foreach (['sub_total' => 'amount', 'discount_total' => 'discount_amount', 'total' => 'final_amount'] as $native => $major) {
                $table->bigInteger($native)->virtualAs("ROUND(COALESCE($major, 0) * 100)");
            }
        });

        Schema::create($prefix.'order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders');
            $table->nullableMorphs('purchasable');
            $table->string('type');
            $table->string('description');
            $table->string('option')->nullable();
            $table->string('identifier');
            $table->unsignedInteger('quantity');
            $table->unsignedSmallInteger('unit_quantity')->default(1);
            foreach (['unit_price', 'sub_total', 'discount_total', 'tax_total', 'total'] as $amount) {
                $table->unsignedBigInteger($amount);
            }
            $table->json('tax_breakdown');
            $table->text('notes')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });
        Schema::create($prefix.'transactions', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders');
            $table->foreignId('parent_transaction_id')->nullable()->constrained($prefix.'transactions');
            $table->boolean('success');
            $table->string('type');
            $table->string('driver');
            $table->unsignedBigInteger('amount');
            $table->string('reference');
            $table->string('status');
            $table->string('card_type')->nullable();
            $table->string('last_four', 4)->nullable();
            $table->text('notes')->nullable();
            $table->json('meta')->nullable();
            $table->dateTime('captured_at')->nullable();
            $table->timestamps();
            $table->unique(['driver', 'type', 'reference']);
        });
    }

    public function down(): void
    {
        $prefix = config('lunar.database.table_prefix');
        Schema::dropIfExists($prefix.'transactions');
        Schema::dropIfExists($prefix.'order_lines');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('channel_id');
            $table->dropColumn(['currency_code', 'reference', 'placed_at', 'sub_total', 'discount_total', 'total']);
        });
        if (DB::getDriverName() === 'sqlite') {
            foreach (['sub_total', 'total'] as $name) {
                if (Schema::hasColumn('orders', 'storefront_'.$name)) {
                    Schema::table('orders', fn (Blueprint $table) => $table->renameColumn('storefront_'.$name, $name));
                }
            }
        }
        Schema::dropIfExists($prefix.'channels');
        Schema::dropIfExists($prefix.'currencies');
        // The activity log is shared with other package integrations.
    }
};
