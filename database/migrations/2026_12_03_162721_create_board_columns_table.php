<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Colunas de cada quadro (Funil, Backlog, Tarefas): as fixas da task (is_system) e as personalizadas, criadas no
     * Metrics ou trazidas do Monday. Os valores das personalizadas ficam em task_custom_values, um por task e coluna;
     * value_text e value_number repetem o valor num formato pesquisável, para os filtros.
     */
    public function up(): void
    {
        Schema::create('board_columns', function (Blueprint $table) {
            $table->id();
            $table->string('board', 20);
            $table->string('key', 100);
            $table->string('label', 120);
            $table->string('type', 20);
            $table->json('settings')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('hidden')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->string('monday_column_id', 100)->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();

            $table->unique(['board', 'key']);
            $table->index(['board', 'position']);
            $table->index(['board', 'monday_column_id']);
        });

        Schema::create('task_custom_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('board_column_id')->constrained()->cascadeOnDelete();
            $table->json('value');
            $table->text('value_text')->nullable();
            $table->decimal('value_number', 20, 4)->nullable();
            $table->timestamps();

            $table->unique(['task_id', 'board_column_id']);
            $table->index(['board_column_id', 'value_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_custom_values');
        Schema::dropIfExists('board_columns');
    }
};
