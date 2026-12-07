<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->changeNullability(true);
    }

    public function down(): void
    {
        if (DB::table('chatwoot_contacts')->whereNull('contact_id')->orWhereNull('widget_token')->orWhereNull('verified_at')->exists()) {
            throw new RuntimeException('Complete pending Chatwoot identities before restoring required contact fields.');
        }
        $this->changeNullability(false);
    }

    private function changeNullability(bool $nullable): void
    {
        Schema::table('chatwoot_contacts', function (Blueprint $table) use ($nullable): void {
            $table->unsignedBigInteger('contact_id')->nullable($nullable)->change();
            $table->text('widget_token')->nullable($nullable)->change();
            $table->timestamp('verified_at')->nullable($nullable)->change();
        });
    }
};
