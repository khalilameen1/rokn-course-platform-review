<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('report_conversations')) {
            Schema::create('report_conversations', function (Blueprint $table): void {
                $table->foreignId('report_id')->primary()->constrained('feedback_reports')->cascadeOnDelete();
                $table->char('account_key', 64);
                $table->unsignedBigInteger('inbox_id');
                $table->unsignedBigInteger('conversation_id');
                $table->unique(['account_key', 'conversation_id']);
            });
        }
        $this->completeReportForeignKey('report_conversations');
        if (! Schema::hasIndex('report_conversations', ['account_key', 'conversation_id'], 'unique')) {
            Schema::table('report_conversations', fn (Blueprint $table) => $table->unique(['account_key', 'conversation_id']));
        }

        if (! Schema::hasTable('report_reply_receipts')) {
            Schema::create('report_reply_receipts', function (Blueprint $table): void {
                $table->foreignId('report_id')->constrained('feedback_reports')->cascadeOnDelete();
                $table->unsignedBigInteger('message_id');
                $table->primary(['report_id', 'message_id']);
            });
        }
        $this->completeReportForeignKey('report_reply_receipts');

        if (! Schema::hasColumn('support_case_messages', 'chatwoot_attempted_at')) {
            Schema::table('support_case_messages', fn (Blueprint $table) => $table->timestamp('chatwoot_attempted_at')->nullable());
        }
        if (! Schema::hasColumn('support_case_messages', 'chatwoot_message_id')) {
            Schema::table('support_case_messages', fn (Blueprint $table) => $table->unsignedBigInteger('chatwoot_message_id')->nullable());
        }
    }

    private function completeReportForeignKey(string $tableName): void
    {
        $target = Schema::getConnection()->getTablePrefix().'feedback_reports';
        foreach (Schema::getForeignKeys($tableName) as $foreignKey) {
            if ($foreignKey['columns'] !== ['report_id']) {
                continue;
            }
            if ($foreignKey['foreign_table'] !== $target
                || $foreignKey['foreign_columns'] !== ['id']
                || $foreignKey['on_delete'] !== 'cascade') {
                throw new RuntimeException("Unexpected report foreign key on {$tableName}.");
            }

            return;
        }

        Schema::table($tableName, fn (Blueprint $table) => $table
            ->foreign('report_id')->references('id')->on('feedback_reports')->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::table('support_case_messages', fn (Blueprint $table) => $table->dropColumn(['chatwoot_attempted_at', 'chatwoot_message_id']));
        Schema::dropIfExists('report_reply_receipts');
        Schema::dropIfExists('report_conversations');
    }
};
