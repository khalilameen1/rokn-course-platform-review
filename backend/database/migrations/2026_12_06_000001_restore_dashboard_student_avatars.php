<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('photos')->where('photoable_type', 'App\\Models\\User')->where('type', 'featured')
            ->where('path', 'like', 'users/%')
            ->whereIn('photoable_id', DB::table('users')->select('id')->where('role', 'client')
                ->whereNotNull('authoring_request_id')->whereNull('deleted_at')->whereNull('profile_image'))
            ->chunkById(200, function ($photos): void {
                foreach ($photos as $photo) {
                    // The dashboard uploader records an attempt UUID and hashed filename.
                    // Other featured photos have never been authoritative learner avatars.
                    if (! preg_match('~^users/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}/[a-f0-9]{64}\.(?:jpg|jpeg|png|webp)$~iD', $photo->path)) {
                        continue;
                    }
                    DB::transaction(function () use ($photo): void {
                        $adopted = DB::table('users')->where('id', $photo->photoable_id)->where('role', 'client')
                            ->whereNotNull('authoring_request_id')->whereNull('deleted_at')->whereNull('profile_image')
                            ->update(['profile_image' => $photo->path, 'profile_revision' => DB::raw('profile_revision + 1')]);
                        if ($adopted) {
                            DB::table('photos')->where('id', $photo->id)->where('path', $photo->path)->delete();
                        }
                    });
                }
            });
    }

    public function down(): void
    {
        // Learners may have replaced the recovered photo since the migration.
    }
};
