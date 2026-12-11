<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FIELDS = ['site_name_ar', 'site_name_en', 'email', 'phone', 'seo_meta_title_ar',
        'seo_meta_description_ar', 'seo_meta_title_en', 'seo_meta_description_en', 'support_whatsapp_url', 'english_translation'];

    public function up(): void
    {
        $columns = array_values(array_intersect(self::FIELDS, Schema::getColumnListing('settings')));
        $row = DB::table('settings')->orderBy('id')->first();
        foreach (self::FIELDS as $name) {
            $value = $row->{$name} ?? null;
            DB::table('app_setting_values')->insertOrIgnore([
                'group' => 'site', 'name' => $name,
                'payload' => json_encode($name === 'english_translation' ? (bool) $value : $value, JSON_THROW_ON_ERROR),
            ]);
        }
        if (! $columns) {
            return;
        }
        foreach (DB::table('settings')->where('id', '>', $row->id ?? 0)->orderBy('id')->cursor() as $other) {
            $values = array_intersect_key((array) $other, array_flip($columns));
            DB::table('app_setting_values')->updateOrInsert(['group' => 'retired_site', 'name' => (string) $other->id],
                ['payload' => json_encode($values, JSON_THROW_ON_ERROR)]);
        }
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn($columns));
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table): void {
            foreach (self::FIELDS as $field) {
                if ($field === 'english_translation') {
                    $table->boolean($field)->default(false);
                } elseif (str_starts_with($field, 'seo_meta_description')) {
                    $table->text($field)->nullable();
                } else {
                    $table->string($field)->nullable();
                }
            }
        });
        $values = DB::table('app_setting_values')->where('group', 'site')->pluck('payload', 'name')
            ->map(fn ($payload) => json_decode($payload, true, 512, JSON_THROW_ON_ERROR))->all();
        $id = DB::table('settings')->orderBy('id')->value('id');
        if ($id !== null) {
            DB::table('settings')->where('id', $id)->update($values);
        } elseif (array_filter($values)) {
            DB::table('settings')->insert($values);
        }
        foreach (DB::table('app_setting_values')->where('group', 'retired_site')->get() as $archive) {
            DB::table('settings')->where('id', $archive->name)->update(json_decode($archive->payload, true, 512, JSON_THROW_ON_ERROR));
        }
        DB::table('app_setting_values')->whereIn('group', ['site', 'retired_site'])->delete();
    }
};
