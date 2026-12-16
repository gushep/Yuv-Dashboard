<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Nome dos quadros, para desempatar visões que tinham o mesmo nome em quadros diferentes. */
    private const BOARD_LABELS = ['tarefas' => 'Tarefas', 'funil' => 'Funil', 'backlog' => 'Backlog'];

    /**
     * A tela Tarefas virou uma lista única com todos os quadros: as visões deixam de pertencer a um quadro (board null).
     * Para manter o que cada uma mostrava, a visão de um quadro só ganha a condição "Quadro é <quadro>" no filtro
     * avançado; as que já mostravam todos os quadros (allBoards, a Visão 360°) ficam sem ela. As visões antigas que só
     * tinham os filtros simples passam para a configuração. As visões padrão (compartilhadas) ganham uma ordem única:
     * Tarefas, Funil e Backlog, cada quadro na ordem que já tinha, depois das que já eram globais. Nome repetido ganha o
     * nome do quadro. Roda de novo sem efeito: só converte as visões que ainda têm quadro.
     */
    public function up(): void
    {
        $boards = array_keys(self::BOARD_LABELS);
        $views = DB::table('task_saved_views')->whereNotNull('board')->get()
            ->sortBy(fn (object $view): string => sprintf('%d-%010d-%010d', array_search($view->board, $boards, true), $view->position, $view->id));
        $names = DB::table('task_saved_views')->whereNull('board')->get(['user_id', 'shared', 'name'])
            ->mapWithKeys(fn (object $view): array => [$this->nameKey($view, $view->name) => true])->all();
        $global = DB::table('task_saved_views')->whereNull('board')->where('shared', true);
        $position = $global->exists() ? (int) $global->max('position') + 1 : 0;

        DB::transaction(function () use ($views, &$names, &$position): void {
            foreach ($views as $view) {
                $name = $view->name;
                if (isset($names[$this->nameKey($view, $name)])) {
                    $name = mb_substr($view->name, 0, 70).' ('.(self::BOARD_LABELS[$view->board] ?? $view->board).')';
                }
                $names[$this->nameKey($view, $name)] = true;
                $changes = ['board' => null, 'name' => $name, 'config' => json_encode($this->globalConfig($view))];
                if ($view->shared) {
                    $changes['position'] = $position++;
                }
                DB::table('task_saved_views')->where('id', $view->id)->update($changes);
            }
        });
    }

    /**
     * Sem volta automática: a condição do quadro já fica no filtro de cada visão (a 2026_12_15_134537 devolve as
     * visões globais ao quadro Tarefas se for desfeita).
     */
    public function down(): void
    {
        //
    }

    /** Nome único entre as visões padrão e, nas pessoais, entre as da mesma pessoa. */
    private function nameKey(object $view, string $name): string
    {
        return ($view->shared ? 'shared' : 'user-'.$view->user_id).'|'.mb_strtolower($name);
    }

    /**
     * Configuração da visão na lista única: a de antes (ou a convertida dos filtros simples) com a condição do quadro.
     *
     * @return array<string, mixed>
     */
    private function globalConfig(object $view): array
    {
        $config = json_decode((string) $view->config, true) ?: $this->legacyConfig($view);
        if (! empty($config['allBoards'])) {
            return $config;
        }
        $config['filter'] = $this->withBoardRule($config['filter'] ?? null, $view->board);

        return $config;
    }

    /**
     * Visões antigas, só com os filtros simples (tipo, prioridade, sprint, épico, responsável, busca, arquivadas e
     * ordenação): o mesmo que a tela fazia ao abri-las (configFromView em public/kanban.js).
     *
     * @return array<string, mixed>
     */
    private function legacyConfig(object $view): array
    {
        $filters = json_decode((string) $view->filters, true) ?: [];
        $rules = [];
        foreach (['type' => 'type', 'priority' => 'priority'] as $key => $column) {
            if (! empty($filters[$key])) {
                $rules[] = ['column' => $column, 'operator' => 'is', 'value' => [$filters[$key]]];
            }
        }
        foreach (['sprint' => 'sprints', 'epic' => 'epic'] as $key => $column) {
            if (! empty($filters[$key])) {
                $rules[] = ['column' => $column, 'operator' => 'is', 'value' => [(int) $filters[$key]]];
            }
        }
        $sort = ! empty($filters['sort']) && $filters['sort'] !== 'board'
            ? ['key' => $filters['sort'], 'direction' => ($filters['direction'] ?? '') === 'desc' ? 'desc' : 'asc']
            : null;

        return array_filter([
            'filter' => ['conjunction' => 'and', 'rules' => $rules],
            'people' => empty($filters['assignee']) ? [] : [(int) $filters['assignee']],
            'search' => (string) ($filters['search'] ?? ''),
            'archived' => (bool) ($filters['archived'] ?? false),
            'groupBy' => $view->mode === 'list' ? '' : ($view->board === 'tarefas' ? 'sprints' : 'status'),
            'sort' => $sort,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Junta "Quadro é <quadro>" ao filtro avançado sem mudar o resto: no filtro "E" vira mais uma condição; no "Ou" o
     * filtro antigo vira um grupo ao lado da condição (se já tiver grupos, a condição entra em cada parte "E").
     *
     * @param  array<string, mixed>|null  $filter
     * @return array{conjunction: string, rules: list<array<string, mixed>>}
     */
    private function withBoardRule(?array $filter, string $board): array
    {
        $rule = ['column' => 'board', 'operator' => 'is', 'value' => [$board]];
        $rules = array_values($filter['rules'] ?? []);
        if (($filter['conjunction'] ?? 'and') !== 'or' || $rules === []) {
            return ['conjunction' => 'and', 'rules' => [...$rules, $rule]];
        }
        $hasGroups = array_filter($rules, fn (array $each): bool => isset($each['rules'])) !== [];
        if (! $hasGroups) {
            return ['conjunction' => 'and', 'rules' => [$rule, ['conjunction' => 'or', 'rules' => $rules]]];
        }

        return ['conjunction' => 'or', 'rules' => array_map(function (array $each) use ($rule): array {
            if (! isset($each['rules'])) {
                return ['conjunction' => 'and', 'rules' => [$rule, $each]];
            }

            return ($each['conjunction'] ?? 'and') === 'and' ? [...$each, 'rules' => [...$each['rules'], $rule]] : $each;
        }, $rules)];
    }
};
