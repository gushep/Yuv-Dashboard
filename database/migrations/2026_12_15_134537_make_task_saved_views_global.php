<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A tela Tarefas virou uma lista única: a visão pode ficar sem quadro (board null = vale para a lista inteira) e o
     * nome deixa de ser único por quadro (a regra de nome único fica na validação: entre as visões padrão e, nas
     * pessoais, entre as da mesma pessoa). O índice em user_id entra antes, porque a chave estrangeira usava o único.
     */
    public function up(): void
    {
        Schema::table('task_saved_views', function (Blueprint $table) {
            $table->index('user_id');
        });
        Schema::table('task_saved_views', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'board', 'name']);
            $table->string('board', 20)->nullable()->change();
        });
    }

    /**
     * As visões sem quadro voltam para o quadro Tarefas, com o filtro por quadro que ganharam.
     */
    public function down(): void
    {
        DB::table('task_saved_views')->whereNull('board')->update(['board' => 'tarefas']);
        Schema::table('task_saved_views', function (Blueprint $table) {
            $table->string('board', 20)->nullable(false)->change();
            $table->unique(['user_id', 'board', 'name']);
        });
        Schema::table('task_saved_views', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
        });
    }
};
