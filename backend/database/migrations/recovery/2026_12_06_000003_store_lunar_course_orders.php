<?php

use Composer\InstalledVersions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private function upstream(string $file): Migration
    {
        $package = InstalledVersions::getInstallPath('lunarphp/core');

        return require $package.'/database/migrations/'.$file.'.php';
    }

    public function up(): void
    {
        $prefix = config('lunar.database.table_prefix');
        $this->ensureCommerceDefaults($prefix);
        $this->ensureOrderColumns($prefix);

        if (! Schema::hasTable($prefix.'order_lines')) {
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
        }
        $this->completeIndex($prefix.'order_lines', ['purchasable_type', 'purchasable_id']);
        $this->completeForeignKey($prefix.'order_lines', 'order_id', 'orders');

        if (! Schema::hasTable($prefix.'transactions')) {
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
        $this->completeIndex($prefix.'transactions', ['driver', 'type', 'reference'], unique: true);
        $this->completeForeignKey($prefix.'transactions', 'order_id', 'orders');
        $this->completeForeignKey($prefix.'transactions', 'parent_transaction_id', $prefix.'transactions');
    }

    private function ensureCommerceDefaults(string $prefix): void
    {
        $this->upstream('2021_08_17_142630_create_activity_log_table')->up();
        $activity = config('activitylog.table_name');
        $this->completeIndex($activity, ['subject_type', 'subject_id'], name: 'subject');
        $this->completeIndex($activity, ['causer_type', 'causer_id'], name: 'causer');
        $this->completeIndex($activity, ['log_name']);

        $channels = $prefix.'channels';
        if (! Schema::hasTable($channels)) {
            $this->upstream('2021_07_29_100000_create_channels_table')->up();
        }
        $this->completeIndex($channels, ['handle'], unique: true);
        $this->completeIndex($channels, ['default']);
        DB::table($channels)->updateOrInsert(
            ['handle' => 'course'],
            static fn (bool $exists): array => $exists ? [] : ['name' => 'Courses', 'default' => true],
        );

        $currencies = $prefix.'currencies';
        if (! Schema::hasTable($currencies)) {
            $this->upstream('2021_07_29_100003_create_currencies_table')->up();
        }
        $this->completeIndex($currencies, ['code'], unique: true);
        foreach (['decimal_places', 'enabled', 'default'] as $column) {
            $this->completeIndex($currencies, [$column]);
        }

        $formatting = array_values(array_intersect(['format', 'decimal_point', 'thousand_point'], Schema::getColumnListing($currencies)));
        if ($formatting !== []) {
            Schema::table($currencies, fn (Blueprint $table) => $table->dropColumn($formatting));
        }
        if (! Schema::hasColumn($currencies, 'sync_prices')) {
            $this->upstream('2025_06_18_100000_add_sync_prices_to_currencies_table')->up();
        }
        DB::table($currencies)->updateOrInsert(
            ['code' => 'EGP'],
            static fn (bool $exists): array => $exists ? [] : [
                'name' => 'Egyptian pound', 'exchange_rate' => 1, 'decimal_places' => 2,
                'enabled' => true, 'default' => true,
            ],
        );
    }

    private function ensureOrderColumns(string $prefix): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // A replay can find the old storefront amounts and the new generated columns together.
            $metadata = array_column(Schema::getColumns('orders'), null, 'name');
            foreach (['sub_total', 'total'] as $name) {
                if (isset($metadata[$name]) && $metadata[$name]['generation'] === null) {
                    Schema::table('orders', fn (Blueprint $table) => $table->renameColumn($name, 'storefront_'.$name));
                }
            }
        }

        // Keep the primary key referenced by receipts, enrolments, reversals and existing checkout URLs.
        $columns = Schema::getColumnListing('orders');
        Schema::table('orders', function (Blueprint $table) use ($columns, $prefix): void {
            if (! in_array('channel_id', $columns, true)) {
                $table->foreignId('channel_id')->nullable()->constrained($prefix.'channels');
            }
            if (! in_array('currency_code', $columns, true)) {
                $table->string('currency_code', 3)->default('EGP');
            }
            if (! in_array('reference', $columns, true)) {
                $table->string('reference')->virtualAs('order_ref');
            }
            if (! in_array('placed_at', $columns, true)) {
                $table->dateTime('placed_at')->nullable()->virtualAs('approved_at');
            }
            foreach (['sub_total' => 'amount', 'discount_total' => 'discount_amount', 'total' => 'final_amount'] as $native => $major) {
                if (! in_array($native, $columns, true)) {
                    $table->bigInteger($native)->virtualAs("ROUND(COALESCE($major, 0) * 100)");
                }
            }
        });
        $this->completeForeignKey('orders', 'channel_id', $prefix.'channels');
    }

    private function completeIndex(string $table, array $columns, bool $unique = false, ?string $name = null): void
    {
        if (! Schema::hasIndex($table, $columns, $unique ? 'unique' : null)) {
            Schema::table($table, static function (Blueprint $blueprint) use ($columns, $unique, $name): void {
                if ($unique) {
                    $blueprint->unique($columns, $name);
                } else {
                    $blueprint->index($columns, $name);
                }
            });
        }
    }

    private function completeForeignKey(string $table, string $column, string $target): void
    {
        $targetTable = Schema::getConnection()->getTablePrefix().$target;
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['columns'] !== [$column]) {
                continue;
            }
            if ($foreignKey['foreign_table'] !== $targetTable || $foreignKey['foreign_columns'] !== ['id']) {
                throw new RuntimeException("Unexpected foreign key on {$table}.{$column}.");
            }

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreign($column)->references('id')->on($target));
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
