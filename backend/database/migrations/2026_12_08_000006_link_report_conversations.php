<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('report_conversations', function (Blueprint $table): void {
            $table->foreignId('report_id')->primary()->constrained('feedback_reports')->cascadeOnDelete();
            $table->char('account_key', 64);
            $table->unsignedBigInteger('inbox_id');
            $table->unsignedBigInteger('conversation_id');
            $table->unique(['account_key', 'conversation_id']);
        });
        Schema::create('report_reply_receipts', function (Blueprint $table): void {
            $table->foreignId('report_id')->constrained('feedback_reports')->cascadeOnDelete();
            $table->unsignedBigInteger('message_id');
            $table->primary(['report_id', 'message_id']);
        });
        Schema::table('support_case_messages', function (Blueprint $table): void {
            $table->timestamp('chatwoot_attempted_at')->nullable();
            $table->unsignedBigInteger('chatwoot_message_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_case_messages', fn (Blueprint $table) => $table->dropColumn(['chatwoot_attempted_at', 'chatwoot_message_id']));
        Schema::dropIfExists('report_reply_receipts');
        Schema::dropIfExists('report_conversations');
    }
};
