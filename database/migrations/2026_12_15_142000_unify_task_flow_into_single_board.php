<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Quadro único (15/12/2026): aprovar e planejar não copiam mais a task, a própria task muda de etapa. `tasks.board`
 * continua como a etapa escondida (funil = demanda, backlog = backlog, tarefas = execução) e não muda aqui. Esta
 * migration arruma os dados que ainda pensavam em três quadros, só pelo query builder (sem observers, automações nem
 * avisos), e pode rodar de novo sem efeito:
 *
 * 1. Cópias: a demanda de origem que já tem uma cópia ativa numa etapa seguinte (a cadeia task em execução → item do
 *    backlog → demanda) é arquivada, para a mesma demanda não aparecer duas vezes na lista única. Cada arquivamento
 *    entra no histórico com a origem "import", que não gera aviso.
 * 2. Visões salvas e rascunhos: a condição "Quadro é <quadro>" (2026_12_15_134650) vira condição de etapa sem quadro:
 *    Tarefas sai; Funil vira "Status é um de" com os status que só existiam no Funil; Backlog vira "Status é um de"
 *    com os que só existiam no Backlog e "Sprint vazia". Agrupar, ordenar e colunas pelo quadro saem.
 * 3. Automações: valem para todas as tasks. Sai a ação "criar task derivada" (derive); a regra que fica sem ação é
 *    desligada (não apagada). Regras repetidas em quadros diferentes (mesmo gatilho, condições e ações) ficam ligadas só
 *    em Tarefas.
 * 4. Colunas fixas: vale o conjunto de Tarefas; as fixas do Funil e do Backlog são arquivadas (não apagadas).
 */
return new class extends Migration
{
    /** Ordem das etapas: a cópia está sempre numa etapa seguinte à da origem. */
    private const STAGES = ['funil' => 0, 'backlog' => 1, 'tarefas' => 2];

    /** Status que só existiam no Funil ("Descontinuado" também existe em Tarefas e fica de fora). */
    private const FUNNEL_STATUSES = ['Novo', 'Necessita Informações', 'Mockup Pendente', 'Dependencia externa', 'Aguardando Validação', 'Validado', 'Adicionado no backlog'];

    /** Status que só existiam no Backlog ("Falta Escopo" também existe em Tarefas e fica de fora). */
    private const BACKLOG_STATUSES = ['Preparado', 'Mockup', 'Refinamento Tecnico', 'Adicionado ao Backlog', 'Ag. Validação'];

    /** Chaves da configuração das visões que listam colunas. */
    private const COLUMN_LISTS = ['hiddenColumns', 'columnOrder', 'collapsedColumns'];

    public function up(): void
    {
        DB::transaction(function (): void {
            $archived = $this->archiveCopiedOrigins();
            $views = $this->convertConfigs('task_saved_views');
            $drafts = $this->convertConfigs('task_view_drafts');
            [$withoutDerive, $duplicates] = $this->convertAutomations();
            $columns = DB::table('board_columns')->whereIn('board', ['funil', 'backlog'])->where('is_system', true)->whereNull('archived_at')
                ->update(['archived_at' => now(), 'updated_at' => now()]);

            Log::info('Quadro único: dados convertidos.', [
                'demandas_arquivadas' => $archived, 'visoes' => $views, 'rascunhos' => $drafts,
                'automacoes_sem_derive' => $withoutDerive, 'automacoes_repetidas_desligadas' => $duplicates, 'colunas_fixas_arquivadas' => $columns,
            ]);
        });
    }

    /**
     * Sem volta automática: as cópias continuam existindo, mas não dá para saber quais origens já estavam arquivadas
     * por outro motivo, e as regras e visões antigas dependiam de quadros que as telas não mostram mais.
     */
    public function down(): void
    {
        //
    }

    /**
     * Arquiva as origens (não arquivadas e não excluídas) de toda task ativa, subindo pela demanda de origem enquanto a
     * origem estiver numa etapa anterior.
     */
    private function archiveCopiedOrigins(): int
    {
        $tasks = DB::table('tasks')->get(['id', 'board', 'demand_id', 'archived_at', 'deleted_at'])->keyBy('id');
        $origins = [];
        foreach ($tasks as $task) {
            if ($task->archived_at !== null || $task->deleted_at !== null) {
                continue;
            }
            $current = $task;
            $seen = [$current->id => true];
            while ($current->demand_id !== null && ($origin = $tasks->get($current->demand_id)) !== null && ! isset($seen[$origin->id])
                && (self::STAGES[$origin->board] ?? 9) < (self::STAGES[$current->board] ?? 0)) {
                $seen[$origin->id] = true;
                if ($origin->archived_at === null && $origin->deleted_at === null) {
                    $origins[$origin->id] = true;
                }
                $current = $origin;
            }
        }
        $now = now();
        foreach (array_chunk(array_keys($origins), 500) as $ids) {
            DB::table('tasks')->whereIn('id', $ids)->update(['archived_at' => $now]);
            DB::table('task_events')->insert(array_map(fn (int $id): array => [
                'task_id' => $id, 'user_id' => null, 'field' => 'archived_at', 'from_value' => null,
                'to_value' => json_encode($now->format('Y-m-d H:i:s')), 'source' => 'import', 'occurred_at' => $now,
            ], $ids));
        }

        return count($origins);
    }

    /** Converte a configuração das visões (ou dos rascunhos) que ainda citam o quadro. */
    private function convertConfigs(string $table): int
    {
        $changed = 0;
        foreach (DB::table($table)->orderBy('id')->get(['id', 'config']) as $row) {
            $config = json_decode((string) $row->config, true);
            if (! is_array($config)) {
                continue;
            }
            $converted = $this->convertConfig($config);
            if ($converted !== $config) {
                DB::table($table)->where('id', $row->id)->update(['config' => json_encode($converted, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function convertConfig(array $config): array
    {
        if (is_array($config['filter'] ?? null) && is_array($config['filter']['rules'] ?? null)) {
            $config['filter'] = $this->convertGroup($config['filter'], true);
        }
        if (($config['groupBy'] ?? null) === 'board') {
            $config['groupBy'] = 'status';
        }
        if (is_array($config['sort'] ?? null) && ($config['sort']['key'] ?? null) === 'board') {
            $config['sort'] = ['key' => 'position', 'direction' => 'asc'];
        }
        foreach (self::COLUMN_LISTS as $key) {
            if (is_array($config[$key] ?? null) && in_array('board', $config[$key], true)) {
                $config[$key] = array_values(array_filter($config[$key], fn (mixed $column): bool => $column !== 'board'));
            }
        }

        return $config;
    }

    /**
     * Troca as condições de quadro do grupo. Num grupo "E" a condição do Backlog vira duas condições; num grupo "Ou" vira
     * um grupo "E" (só na raiz, porque grupos não ficam dentro de grupos; dentro de um grupo vale só o status).
     *
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function convertGroup(array $group, bool $root): array
    {
        $and = ($group['conjunction'] ?? 'and') !== 'or';
        $rules = [];
        foreach ($group['rules'] as $rule) {
            if (is_array($rule) && array_key_exists('rules', $rule) && is_array($rule['rules'])) {
                $rules[] = $this->convertGroup($rule, false);

                continue;
            }
            if (! is_array($rule) || ($rule['column'] ?? null) !== 'board') {
                $rules[] = $rule;

                continue;
            }
            $replacement = $this->stageRules($rule);
            if (count($replacement) > 1 && ! $and) {
                $replacement = $root ? [['conjunction' => 'and', 'rules' => $replacement]] : [$replacement[0]];
            }
            array_push($rules, ...$replacement);
        }

        return [...$group, 'rules' => $rules];
    }

    /**
     * Condições de etapa no lugar de "Quadro é ...". Quadro com Tarefas, "não é", vazio ou valor desconhecido: a
     * condição só sai (a lista única mostra tudo).
     *
     * @param  array<string, mixed>  $rule
     * @return list<array<string, mixed>>
     */
    private function stageRules(array $rule): array
    {
        $boards = array_values(array_unique(array_map('strval', (array) ($rule['value'] ?? []))));
        if (($rule['operator'] ?? null) !== 'is' || $boards === [] || array_diff($boards, ['funil', 'backlog']) !== []) {
            return [];
        }
        $statuses = [...(in_array('funil', $boards, true) ? self::FUNNEL_STATUSES : []), ...(in_array('backlog', $boards, true) ? self::BACKLOG_STATUSES : [])];
        $rules = [['column' => 'status', 'operator' => 'is', 'value' => $statuses]];
        if ($boards === ['backlog']) {
            $rules[] = ['column' => 'sprints', 'operator' => 'empty'];
        }

        return $rules;
    }

    /**
     * @return array{0: int, 1: int} regras que perderam a ação "derive" e regras repetidas desligadas
     */
    private function convertAutomations(): array
    {
        $withoutDerive = 0;
        $rules = DB::table('board_automations')->orderBy('id')->get(['id', 'board', 'enabled', 'trigger', 'conditions', 'actions']);
        foreach ($rules as $rule) {
            $actions = json_decode((string) $rule->actions, true) ?: [];
            $kept = array_values(array_filter($actions, fn (mixed $action): bool => ($action['type'] ?? null) !== 'derive'));
            if (count($kept) === count($actions)) {
                continue;
            }
            $rule->actions = json_encode($kept, JSON_UNESCAPED_UNICODE);
            $rule->enabled = (bool) $rule->enabled && $kept !== [];
            DB::table('board_automations')->where('id', $rule->id)->update(['actions' => $rule->actions, 'enabled' => $rule->enabled, 'updated_at' => now()]);
            $withoutDerive++;
        }

        $duplicates = 0;
        $groups = $rules->filter(fn (object $rule): bool => (bool) $rule->enabled)
            ->groupBy(fn (object $rule): string => json_encode([$this->canonical($rule->trigger), $this->canonical($rule->conditions), $this->canonical($rule->actions)]));
        foreach ($groups as $group) {
            if ($group->pluck('board')->unique()->count() < 2) {
                continue;
            }
            $keep = $group->firstWhere('board', 'tarefas') ?? $group->first();
            $repeated = $group->filter(fn (object $rule): bool => $rule->id !== $keep->id && $rule->board !== $keep->board)->pluck('id')->all();
            $duplicates += DB::table('board_automations')->whereIn('id', $repeated)->update(['enabled' => false, 'updated_at' => now()]);
        }

        return [$withoutDerive, $duplicates];
    }

    /** JSON gravado com as chaves em ordem, para comparar regras gravadas por caminhos diferentes. */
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
