<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Configuração da Visão 360°: os três quadros juntos, agrupados por quadro. */
    private const CONFIG = ['allBoards' => true, 'groupBy' => 'board'];

    /**
     * A Visão 360° do sistema (criada sem configuração em 2026_12_04_100100) passa a mostrar Funil, Backlog e Tarefas
     * juntos. Só altera a aba ainda sem configuração: se alguém já a salvou de outro jeito, fica como está.
     */
    public function up(): void
    {
        DB::table('task_saved_views')->where('board', 'tarefas')->where('shared', true)->whereNull('user_id')
            ->where('name', 'Visão 360°')->whereNull('config')
            ->update(['config' => json_encode(self::CONFIG), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('task_saved_views')->where('board', 'tarefas')->where('shared', true)->whereNull('user_id')
            ->where('name', 'Visão 360°')->update(['config' => null]);
    }
};
