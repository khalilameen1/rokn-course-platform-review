<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // AccountDeletionService anonymizes the email before soft deletion.
        // A soft delete alone does not identify a completed erasure.
        $erasedAccounts = DB::table('users')
            ->select('id')
            ->whereNotNull('deleted_at')
            ->where('email', 'like', 'deleted-%@deleted.rokn.local');

        DB::table('project_submissions')
            ->whereIn('user_id', $erasedAccounts)
            ->whereNotNull('feedback')
            ->update(['feedback' => null]);
    }

    public function down(): void
    {
        // Erased personal text cannot be restored by a rollback.
    }
};
