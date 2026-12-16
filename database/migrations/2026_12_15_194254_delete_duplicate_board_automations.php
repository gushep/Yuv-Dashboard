<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Com a lista única, cada quadro antigo deixou a sua cópia da mesma automação, e a lista mostrava a mesma regra até três
 * vezes (2026_12_15_142000 só desligou as cópias). Aqui as cópias saem: regras com o mesmo gatilho, condições e ações
 * ficam numa só, a ligada (de preferência a de Tarefas). O gatilho "uma task for criada" depende da etapa em que a task
 * nasce (o quadro da regra), então só é repetida a regra desse gatilho com a mesma etapa. As execuções das cópias saem
 * junto (cascata). Rodar de novo não muda nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        $deleted = DB::transaction(function (): int {
            $ids = $this->duplicateIds(DB::table('board_automations')->orderBy('id')->get(['id', 'board', 'enabled', 'trigger', 'conditions', 'actions']));

            return $ids === [] ? 0 : DB::table('board_automations')->whereIn('id', $ids)->delete();
        });

        Log::info('Automações repetidas apagadas.', ['apagadas' => $deleted]);
    }

    /** Sem volta: as cópias eram iguais à regra que ficou. */
    public function down(): void
    {
        //
    }

    /**
     * @param  Collection<int, object>  $rules
     * @return list<int>
     */
    private function duplicateIds(Collection $rules): array
    {
        $ids = [];
        $groups = $rules->groupBy(function (object $rule): string {
            $trigger = $this->canonical($rule->trigger);
            $stage = ($trigger['type'] ?? null) === 'task_created' ? $rule->board : null;

            return json_encode([$stage, $trigger, $this->canonical($rule->conditions), $this->canonical($rule->actions)]);
        });
        foreach ($groups as $group) {
            if ($group->count() < 2) {
                continue;
            }
            $keep = $group->first(fn (object $rule): bool => (bool) $rule->enabled && $rule->board === 'tarefas')
                ?? $group->first(fn (object $rule): bool => (bool) $rule->enabled)
                ?? $group->firstWhere('board', 'tarefas')
                ?? $group->first();
            array_push($ids, ...$group->where('id', '!=', $keep->id)->pluck('id')->all());
        }

        return $ids;
    }

    /** JSON com as chaves em ordem, para comparar regras gravadas por caminhos diferentes. */
    private function canonical(?string $json): mixed
    {
        return $this->sorted(json_decode((string) $json, true));
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $each): mixed => $this->sorted($each), $value);
    }
};
