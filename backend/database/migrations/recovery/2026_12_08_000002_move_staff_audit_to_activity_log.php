<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_audit_logs')) {
            return;
        }

        $this->move(DB::table('admin_audit_logs'), 'activity_log', function ($row): array {
            $properties = (array) $row;
            foreach (['id', 'actor_id', 'occurred_at', 'route_name', 'path'] as $column) {
                unset($properties[$column]);
            }
            foreach (['changes', 'route_parameters', 'request_fields'] as $column) {
                $properties[$column] = json_decode($properties[$column] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            }
            $properties['original_audit_id'] = $row->id;

            // Keep the historical actor type if a later release adds an Eloquent morph alias.
            return [
                'log_name' => 'staff', 'event' => $row->route_name, 'description' => $row->path,
                'causer_id' => $row->actor_id, 'causer_type' => $row->actor_id ? 'App\\Models\\User' : null,
                'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
                'created_at' => $row->occurred_at, 'updated_at' => $row->occurred_at,
            ];
        });
        Schema::drop('admin_audit_logs');
    }

    public function down(): void
    {
        if (! Schema::hasTable('admin_audit_logs')) {
            (require dirname(__DIR__).'/2026_08_07_000001_create_admin_audit_logs_table.php')->up();
            Schema::table('admin_audit_logs', function (Blueprint $table): void {
                $table->string('ip_address', 64)->nullable()->change();
                $table->json('changes')->nullable();
            });
        }
        $staff = DB::table('activity_log')->where('log_name', 'staff');
        // Restore original primary keys before auto-incrementing new entries.
        foreach ([true, false] as $imported) {
            $query = clone $staff;
            $query = $imported ? $query->whereNotNull('properties->original_audit_id') : $query->whereNull('properties->original_audit_id');
            $this->move($query, 'admin_audit_logs', function ($row): array {
                $fields = json_decode($row->properties, true, flags: JSON_THROW_ON_ERROR);
                $id = $fields['original_audit_id'] ?? null;
                unset($fields['original_audit_id']);
                foreach (['changes', 'route_parameters', 'request_fields'] as $column) {
                    $fields[$column] = isset($fields[$column]) ? json_encode($fields[$column], JSON_THROW_ON_ERROR) : null;
                }

                return $fields + [
                    'id' => $id, 'actor_id' => $row->causer_id && DB::table('users')->where('id', $row->causer_id)->exists() ? $row->causer_id : null,
                    'path' => $row->description, 'route_name' => $row->event, 'occurred_at' => $row->created_at,
                ];
            });
        }
    }

    private function move(Builder $source, string $destination, Closure $fields): void
    {
        $source->chunkById(250, function ($rows) use ($source, $destination, $fields): void {
            DB::transaction(function () use ($rows, $source, $destination, $fields): void {
                foreach ($rows as $row) {
                    DB::table($destination)->insert($fields($row));
                }
                (clone $source)->whereIn('id', $rows->pluck('id'))->delete();
            });
        });
    }
};
