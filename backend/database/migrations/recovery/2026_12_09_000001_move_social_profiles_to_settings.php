<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const FIELDS = ['facebook_url', 'youtube_url', 'instagram_url', 'tiktok_url', 'whatsapp_url', 'telegram_url'];

    public function up(): void
    {
        if (! Schema::hasTable('app_setting_values')) {
            Schema::create('app_setting_values', function (Blueprint $table): void {
                $table->id();
                $table->string('group');
                $table->string('name');
                $table->boolean('locked')->default(false);
                $table->json('payload');
                $table->timestamps();
                $table->unique(['group', 'name']);
            });
        }
        if (! Schema::hasIndex('app_setting_values', ['group', 'name'], 'unique')) {
            Schema::table('app_setting_values', fn (Blueprint $table) => $table->unique(['group', 'name']));
        }
        foreach (self::FIELDS as $name) {
            DB::table('app_setting_values')->insertOrIgnore(['group' => 'social_profiles', 'name' => $name, 'payload' => 'null']);
        }
        $columns = array_values(array_intersect(self::FIELDS, Schema::getColumnListing('design_settings')));
        if ($columns === []) {
            return;
        }
        $archive = require __DIR__.'/merge-settings-archive.php';
        $current = DB::table('design_settings')->whereNull('deleted_at')->orderBy('id')->value('id');
        foreach (DB::table('design_settings')->orderBy('id')->cursor() as $row) {
            $values = array_intersect_key((array) $row, array_flip($columns));
            if ($row->id != $current) {
                $archive('retired_design_links', (string) $row->id, $values);

                continue;
            }
            foreach ($values as $name => $value) {
                DB::table('app_setting_values')->updateOrInsert(['group' => 'social_profiles', 'name' => $name],
                    ['payload' => json_encode($value, JSON_THROW_ON_ERROR)]);
            }
        }
        Schema::table('design_settings', fn (Blueprint $table) => $table->dropColumn($columns));
    }

    public function down(): void
    {
        if (! Schema::hasColumn('design_settings', 'facebook_url')) {
            Schema::table('design_settings', function (Blueprint $table): void {
                foreach (self::FIELDS as $name) {
                    $table->string($name, 2048)->nullable();
                }
            });
        }
        $values = DB::table('app_setting_values')->where('group', 'social_profiles')->pluck('payload', 'name')
            ->map(fn (string $payload) => json_decode($payload, true, 512, JSON_THROW_ON_ERROR))->all();
        foreach (DB::table('app_setting_values')->where('group', 'retired_design_links')->get() as $archive) {
            DB::table('design_settings')->where('id', $archive->name)->update(json_decode($archive->payload, true, 512, JSON_THROW_ON_ERROR));
        }
        if ($values !== []) {
            $id = DB::table('design_settings')->whereNull('deleted_at')->orderBy('id')->value('id');
            if ($id !== null) {
                DB::table('design_settings')->where('id', $id)->update($values);
            } elseif (array_filter($values) !== []) {
                DB::table('design_settings')->insert($values);
            }
        }
        Schema::drop('app_setting_values');
    }
};
