<?php

use App\Support\DefaultBoardAutomations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Grava como regras editáveis as automações que os quadros já tinham: as fixas do Metrics e as lidas do Monday
     * (DefaultBoardAutomations). Regras com o mesmo nome no mesmo quadro não são duplicadas.
     */
    public function up(): void
    {
        $positions = [];
        $now = now();
        foreach (DefaultBoardAutomations::rules() as $rule) {
            $board = $rule['board']->value;
            $positions[$board] = ($positions[$board] ?? 0) + 1;
            if (DB::table('board_automations')->where('board', $board)->where('name', $rule['name'])->exists()) {
                continue;
            }
            DB::table('board_automations')->insert([
                'board' => $board,
                'name' => $rule['name'],
                'enabled' => $rule['enabled'],
                'trigger' => json_encode($rule['trigger'], JSON_UNESCAPED_UNICODE),
                'conditions' => json_encode($rule['conditions'], JSON_UNESCAPED_UNICODE),
                'actions' => json_encode($rule['actions'], JSON_UNESCAPED_UNICODE),
                'position' => $positions[$board],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        foreach (DefaultBoardAutomations::rules() as $rule) {
            DB::table('board_automations')->where('board', $rule['board']->value)->where('name', $rule['name'])->delete();
        }
    }
};
