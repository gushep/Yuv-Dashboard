<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tasks movidas em massa do Funil e do Backlog para Tarefas guardaram os valores das colunas próprias na coluna do
 * quadro de origem (o Mover não descarta quando o destino não tem a coluna). Aqui Tarefas ganha essas colunas (mesma
 * chave, rótulo, tipo e opções; opções de colunas de mesma chave são unidas) e os valores passam para elas. Pode rodar
 * de novo sem duplicar: coluna existente é reaproveitada e valor já preenchido em Tarefas é mantido.
 */
return new class extends Migration
{
    public function up(): void
    {
        $orphans = DB::table('task_custom_values as v')
            ->join('tasks as t', 't.id', '=', 'v.task_id')
            ->join('board_columns as c', 'c.id', '=', 'v.board_column_id')
            ->where('t.board', 'tarefas')->where('c.board', '!=', 'tarefas')
            ->select('v.id', 'v.task_id', 'c.id as column_id')
            ->get();
        if ($orphans->isEmpty()) {
            return;
        }
        $targets = [];
        foreach (DB::table('board_columns')->whereIn('id', $orphans->pluck('column_id')->unique())->orderBy('board')->orderBy('position')->get() as $source) {
            $targets[$source->id] = $this->targetFor($source);
        }
        foreach ($orphans as $orphan) {
            $target = $targets[$orphan->column_id];
            $taken = DB::table('task_custom_values')->where('task_id', $orphan->task_id)->where('board_column_id', $target)->exists();
            if (! $taken) {
                DB::table('task_custom_values')->where('id', $orphan->id)->update(['board_column_id' => $target, 'updated_at' => now()]);
            }
        }
    }

    /** Coluna de Tarefas com a mesma chave e tipo; sem ela, cria uma cópia no fim da lista. Une as opções. */
    private function targetFor(object $source): int
    {
        $existing = DB::table('board_columns')->where('board', 'tarefas')->where('key', $source->key)->where('type', $source->type)->first();
        if ($existing === null) {
            $position = (int) DB::table('board_columns')->where('board', 'tarefas')->max('position') + 10;

            return (int) DB::table('board_columns')->insertGetId([
                'board' => 'tarefas', 'key' => $this->freeKey($source->key), 'label' => $source->label, 'type' => $source->type,
                'settings' => $source->settings, 'position' => $position, 'hidden' => false, 'archived_at' => null,
                'monday_column_id' => null, 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $settings = json_decode((string) $existing->settings, true) ?: [];
        $extra = json_decode((string) $source->settings, true)['options'] ?? [];
        if ($extra !== []) {
            $labels = array_column($settings['options'] ?? [], 'label');
            foreach ($extra as $option) {
                if (! in_array($option['label'] ?? null, $labels, true)) {
                    $settings['options'][] = $option;
                }
            }
            DB::table('board_columns')->where('id', $existing->id)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }

        return (int) $existing->id;
    }

    /** A chave pode existir em Tarefas com outro tipo: usa um sufixo livre. */
    private function freeKey(string $key): string
    {
        $candidate = $key;
        for ($n = 2; DB::table('board_columns')->where('board', 'tarefas')->where('key', $candidate)->exists(); $n++) {
            $candidate = "{$key}_{$n}";
        }

        return $candidate;
    }

    public function down(): void
    {
        // Os valores ficam nas colunas de Tarefas: voltar exigiria saber de que quadro cada task veio.
    }
};
