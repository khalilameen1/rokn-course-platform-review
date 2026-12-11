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
        if (! Schema::hasTable('student_broker_accounts')) {
            Schema::create('student_broker_accounts', function (Blueprint $table): void {
                $table->char('realm', 64);
                $table->uuid('subject');
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->primary(['realm', 'subject']);
            });
        }

        // MySQL can commit the table before adding its user constraint.
        $users = Schema::getConnection()->getTablePrefix().'users';
        foreach (Schema::getForeignKeys('student_broker_accounts') as $foreignKey) {
            if ($foreignKey['columns'] !== ['user_id']) {
                continue;
            }
            if ($foreignKey['foreign_table'] !== $users
                || $foreignKey['foreign_columns'] !== ['id']
                || $foreignKey['on_delete'] !== 'cascade') {
                throw new RuntimeException('Unexpected user foreign key on student_broker_accounts.');
            }

            return;
        }

        Schema::table('student_broker_accounts', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_broker_accounts');
    }
};
