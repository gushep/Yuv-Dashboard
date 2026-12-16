<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A tela Tarefas virou uma lista única e as tasks não mudam mais de quadro. Sai das automações salvas a ação "mover
 * para o quadro" (move_board); a regra que fica sem ação e a regra com o gatilho "uma task for movida para este quadro"
 * (moved_to_board) são desativadas, não apagadas, para manter o histórico de execuções (task_automation_runs). Pode
 * rodar de novo sem efeito.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('board_automations')->orderBy('id')->get(['id', 'enabled', 'trigger', 'actions']) as $rule) {
            $trigger = json_decode((string) $rule->trigger, true) ?: [];
            $actions = json_decode((string) $rule->actions, true) ?: [];
            $kept = array_values(array_filter($actions, fn (mixed $action): bool => ($action['type'] ?? null) !== 'move_board'));
            $enabled = (bool) $rule->enabled && $kept !== [] && ($trigger['type'] ?? null) !== 'moved_to_board';
            if (count($kept) === count($actions) && $enabled === (bool) $rule->enabled) {
                continue;
            }
            DB::table('board_automations')->where('id', $rule->id)->update([
                'actions' => json_encode($kept, JSON_UNESCAPED_UNICODE),
                'enabled' => $enabled,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // As ações removidas não voltam: o mover entre quadros não existe mais.
    }
};
