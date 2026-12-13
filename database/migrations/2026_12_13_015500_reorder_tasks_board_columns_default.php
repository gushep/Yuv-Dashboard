<?php

use App\Services\BoardColumns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Reordena as colunas fixas de cada quadro para a sequência padrão da tabela principal (sem alterar visões
     * personalizadas salvas pelos usuários em task_saved_views).
     */
    public function up(): void
    {
        $order = BoardColumns::SYSTEM_ORDER;
        $boards = DB::table('board_columns')->distinct()->pluck('board');

        foreach ($boards as $board) {
            foreach ($order as $index => $key) {
                DB::table('board_columns')
                    ->where('board', $board)
                    ->where('key', $key)
                    ->where('is_system', true)
                    ->update(['position' => ($index + 1) * 10]);
            }

            $custom = DB::table('board_columns')
                ->where('board', $board)
                ->where('is_system', false)
                ->orderBy('position')
                ->orderBy('id')
                ->pluck('id');

            $base = (count($order) + 1) * 10;
            foreach ($custom as $offset => $id) {
                DB::table('board_columns')->where('id', $id)->update(['position' => $base + ($offset + 1) * 10]);
            }
        }
    }

    public function down(): void
    {
        // Sem rollback: a ordem anterior variava por instalação e visões salvas pelo usuário.
    }
};
