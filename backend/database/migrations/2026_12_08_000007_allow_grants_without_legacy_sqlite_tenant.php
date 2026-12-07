<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        // Older local fixtures still set tenant_id. Make it optional without rebuilding
        // referenced tables or losing the course-code type check and existing values.
        DB::transaction(function (): void {
            foreach (['course_codes', 'course_code_usages', 'course_enrollments'] as $table) {
                if (! Schema::hasColumn($table, 'tenant_id')) {
                    continue;
                }
                Schema::table($table, fn (Blueprint $schema) => $schema->unsignedBigInteger('legacy_tenant_id')->nullable());
                DB::table($table)->update(['legacy_tenant_id' => DB::raw('tenant_id')]);
                Schema::table($table, fn (Blueprint $schema) => $schema->dropIndex(['tenant_id']));
                Schema::table($table, fn (Blueprint $schema) => $schema->dropColumn('tenant_id'));
                Schema::table($table, fn (Blueprint $schema) => $schema->renameColumn('legacy_tenant_id', 'tenant_id'));
                Schema::table($table, fn (Blueprint $schema) => $schema->index('tenant_id'));
            }
        });
    }

    public function down(): void
    {
        // Rows created after this migration have no tenant to restore.
    }
};
