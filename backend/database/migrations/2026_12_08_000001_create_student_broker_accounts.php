<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_broker_accounts', function (Blueprint $table): void {
            $table->char('realm', 64);
            $table->uuid('subject');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['realm', 'subject']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_broker_accounts');
    }
};
