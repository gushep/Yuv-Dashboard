<?php

namespace App\Services;

use App\Support\TaskStatuses;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Simplificação para os 12 status oficiais (16/12/2026): leva as tasks, o catálogo de opções, as automações, as visões
 * pessoais e os rascunhos dos nomes antigos para os novos, com backup e volta.
 *
 * Tudo pelo query builder (nada de Eloquent): não roda observer, automações, espelho nem avisos, e não mexe em
 * updated_at, starts_on nem completed_on. Vale para todas as tasks, inclusive arquivadas e na lixeira. O histórico antigo
 * não é reescrito: cada task que muda ganha um evento de status com a origem "migration".
 *
 * plan() só lê e é o mesmo cálculo que o comando metrics:status-simulation mostra; migrate() grava; rollback() volta.
 * Pode rodar de novo sem efeito.
 *
 * @phpstan-type PlannedTask array{id: int, name: string, from: string|null, to: string|null, rule: string, archived: bool, trashed: bool, sprints: list<int>, leaves_sprint: bool}
 */
class StatusSimplification
{
    /** Origem dos eventos de histórico gravados pela migração. */
    public const SOURCE = 'migration';

    /** Backup das tasks: status antigo e novo, uma linha por task. */
    public const TASK_BACKUP = 'task_status_migration';

    /** Backup das linhas de configuração alteradas (opções, automações, visões, rascunhos e vínculos de sprint). */
    public const CONFIG_BACKUP = 'task_status_migration_configs';

    /** Regra: o nome antigo vai para o destino padrão de TaskStatuses::MAP. */
    public const RULE_MAP = 'de_para';

    /** Regra: o status já é oficial (ou não há o que mudar). */
    public const RULE_KEPT = 'mantido';

    /** Regra: nome desconhecido, fica como está (aparece no log e no metrics:cutover-check). */
    public const RULE_UNKNOWN = 'desconhecido';

    /** Regra: card ligado a uma sprint com destino fora dos 6 status da sprint vira "A fazer" e continua na sprint. */
    public const RULE_SPRINT = 'sprint_a_fazer';

    /** Regra: "Próx. Sprint" com data de conclusão preenchida já foi entregue. */
    public const RULE_NEXT_SPRINT_DONE = 'prox_sprint_concluida';

    /** Regra: "Despriorizado" volta para o Roadmap e sai da sprint. */
    public const RULE_DEPRIORITIZED = 'despriorizado_roadmap';

    /** Regra: "Pronto para começar" sem sprint fica no Backlog. */
    public const RULE_READY_WITHOUT_SPRINT = 'pronto_sem_sprint';

    /** Regra: "Validado" que já gerou task filha (demand_id) é Priorizado. */
    public const RULE_VALIDATED_WITH_TASK = 'validado_com_task';

    /** Regra: "Validado" sem task filha vai para o Roadmap. */
    public const RULE_VALIDATED = 'validado_sem_task';

    /** Regra: "Aguardando Deploy" com prova de entrega (data de conclusão ou já passou por Implementado). */
    public const RULE_DEPLOY_DELIVERED = 'deploy_entregue';

    /** Regra: "Aguardando Deploy" sem prova de entrega continua aberto, em QA. */
    public const RULE_DEPLOY_PENDING = 'deploy_sem_prova';

    /** Regras que não são o DE/PARA direto: o comando de simulação lista cada task. */
    public const CONDITIONAL_RULES = [
        self::RULE_SPRINT, self::RULE_NEXT_SPRINT_DONE, self::RULE_DEPRIORITIZED, self::RULE_READY_WITHOUT_SPRINT,
        self::RULE_VALIDATED_WITH_TASK, self::RULE_VALIDATED, self::RULE_DEPLOY_DELIVERED, self::RULE_DEPLOY_PENDING, self::RULE_UNKNOWN,
    ];

    /** Nomes antigos de "pronto para começar". */
    private const READY = ['Pronto para começar', 'Pronto pra começar', 'Pronto para iniciar', 'Pronto pra iniciar'];

    /** Gatilhos das automações encadeadas que perdem o sentido e são desligadas. */
    private const CHAINED_TRIGGERS = ['QA - Aprovado', 'CR - Aprovado'];

    /** Gatilho antigo da regra de Retrabalho. */
    private const REWORK_TRIGGER = 'QA - Reprovado';

    private const CHUNK = 500;

    /**
     * Rótulo (normalizado) => id da opção global de status, lido antes de o catálogo ser alterado.
     *
     * @var array<string, int>
     */
    private array $optionIds = [];

    /**
     * O que aconteceria com cada task (todas, inclusive arquivadas e na lixeira). Só lê.
     *
     * @return list<PlannedTask>
     */
    public function plan(): array
    {
        $this->loadOptionIds();
        $sprints = DB::table('sprint_task')->orderBy('sprint_id')->get(['task_id', 'sprint_id'])
            ->groupBy('task_id')->map(fn (Collection $links): array => $links->pluck('sprint_id')->map(fn ($id): int => (int) $id)->all());
        $parents = DB::table('tasks')->whereNotNull('demand_id')->whereNull('deleted_at')->distinct()->pluck('demand_id')
            ->map(fn ($id): int => (int) $id)->flip();
        $tasks = DB::table('tasks')->orderBy('id')->get(['id', 'name', 'status', 'completed_on', 'archived_at', 'deleted_at']);
        $delivered = $this->deliveredThroughHistory($tasks->filter(fn (object $task): bool => self::is($this->legacyName($task->status), 'Aguardando Deploy'))->pluck('id')->all());

        return $tasks->map(function (object $task) use ($sprints, $parents, $delivered): array {
            $links = $sprints->get($task->id, []);
            [$to, $rule, $leaves] = $this->decide($task, $links, $parents->has((int) $task->id), isset($delivered[(int) $task->id]));

            return [
                'id' => (int) $task->id, 'name' => (string) $task->name, 'from' => $task->status, 'to' => $to, 'rule' => $rule,
                'archived' => $task->archived_at !== null, 'trashed' => $task->deleted_at !== null, 'sprints' => $links, 'leaves_sprint' => $leaves,
            ];
        })->values()->all();
    }

    /**
     * Aplica a simplificação e devolve as contagens (também gravadas no log).
     *
     * @return array<string, int>
     */
    public function migrate(): array
    {
        $this->createBackupTables();

        $summary = DB::transaction(function (): array {
            $now = Carbon::now()->startOfSecond();
            $plan = $this->plan();
            foreach ($plan as $task) {
                if ($task['sprints'] !== [] && (blank($task['to']) || $task['rule'] === self::RULE_UNKNOWN)) {
                    throw new \RuntimeException('Task #'.$task['id'].' tem status vazio ou desconhecido em sprint; revise antes de migrar.');
                }
            }
            $options = $this->migrateCatalog($now);
            $changes = array_values(array_filter($plan, fn (array $task): bool => $task['to'] !== $task['from'] || $task['leaves_sprint']));
            $this->backupTasks($changes, $now);
            $this->updateTasks($changes, $now);
            $leftSprint = $this->leaveSprints($changes, $now);
            $automations = $this->migrateAutomations();
            $views = $this->migrateConfigs('task_saved_views', fn ($query) => $query->where('shared', false));
            $drafts = $this->migrateConfigs('task_view_drafts');
            $this->captureAppliedState($changes);

            return [
                'tasks' => count($changes),
                'tasks_arquivadas' => count(array_filter($changes, fn (array $task): bool => $task['archived'])),
                'tasks_na_lixeira' => count(array_filter($changes, fn (array $task): bool => $task['trashed'])),
                'sairam_da_sprint' => $leftSprint,
                ...$options,
                'automacoes' => $automations,
                'visoes_pessoais' => $views,
                'rascunhos' => $drafts,
            ];
        });
        Log::info('Simplificação para os 12 status aplicada.', $summary);

        return $summary;
    }

    /**
     * Volta o que a migração gravou: status (só onde a task ainda está com o status novo), vínculos de sprint, eventos
     * "migration", opções, automações, visões e rascunhos. As tabelas de backup ficam, com a volta marcada.
     *
     * @return array<string, int>
     */
    public function rollback(): array
    {
        if (! Schema::hasTable(self::TASK_BACKUP) || ! Schema::hasTable(self::CONFIG_BACKUP)) {
            return [];
        }

        $summary = DB::transaction(function (): array {
            $now = Carbon::now();
            $rows = DB::table(self::TASK_BACKUP)->whereNull('restored_at')->orderBy('task_id')->get();
            $restored = 0;
            $restoredIds = [];
            foreach ($rows as $row) {
                $current = DB::table('tasks')->where('id', $row->task_id)->first();
                $lastEvent = (int) DB::table('task_events')->where('task_id', $row->task_id)->max('id');
                if ($current === null || $current->updated_at !== $row->task_updated_at || $lastEvent !== (int) $row->event_cursor) {
                    continue;
                }
                $restoredIds[] = (int) $row->task_id;
                $restored += DB::table('tasks')->where('id', $row->task_id)->where('status', $row->new_status)->update(['status' => $row->old_status]);
            }
            $links = 0;
            $events = 0;
            foreach ($rows as $row) {
                $eventIds = json_decode((string) $row->migration_event_ids, true) ?? [];
                $events += DB::table('task_events')->whereIn('id', $eventIds)->where('source', self::SOURCE)->delete();
            }
            $configs = DB::table(self::CONFIG_BACKUP)->whereNull('restored_at')->orderBy('id')->get();
            foreach ($configs as $config) {
                $applied = json_decode((string) $config->new_json, true);
                if ($this->canonicalState($applied) !== $this->canonicalState($this->configState($config->table_name, (int) $config->row_id))) {
                    continue;
                }
                if ($config->table_name === 'sprint_task' && ! in_array((int) $config->row_id, $restoredIds, true)) {
                    continue;
                }
                $old = $config->old_json === null ? null : json_decode((string) $config->old_json, true);
                $links += $this->restoreConfig($config->table_name, (int) $config->row_id, $old, $rows->firstWhere('task_id', $config->row_id), $now);
            }
            DB::table(self::TASK_BACKUP)->whereNull('restored_at')->update(['restored_at' => $now]);
            DB::table(self::CONFIG_BACKUP)->whereNull('restored_at')->update(['restored_at' => $now]);

            return ['tasks' => $restored, 'eventos_apagados' => $events, 'vinculos_de_sprint' => $links, 'configuracoes' => $configs->count()];
        });
        Log::info('Simplificação para os 12 status desfeita.', $summary);

        return $summary;
    }

    /**
     * Destino de uma task: [status novo, regra, sai da sprint].
     *
     * @param  list<int>  $sprints
     * @return array{0: string|null, 1: string, 2: bool}
     */
    private function decide(object $task, array $sprints, bool $hasChildTask, bool $deliveredInHistory): array
    {
        $from = $task->status;
        $name = $this->legacyName($from);
        $inSprint = $sprints !== [];
        if (blank($from)) {
            return [$from, self::RULE_KEPT, false];
        }
        if (self::is($name, 'Despriorizado')) {
            return [TaskStatuses::ROADMAP, self::RULE_DEPRIORITIZED, $inSprint];
        }
        if (self::is($name, 'Próx. Sprint') && $task->completed_on !== null) {
            return [TaskStatuses::DONE, self::RULE_NEXT_SPRINT_DONE, false];
        }
        if (self::is($name, 'Validado')) {
            [$to, $rule] = $hasChildTask ? [TaskStatuses::PRIORITIZED, self::RULE_VALIDATED_WITH_TASK] : [TaskStatuses::ROADMAP, self::RULE_VALIDATED];
        } elseif (self::is($name, 'Aguardando Deploy')) {
            [$to, $rule] = $task->completed_on !== null || $deliveredInHistory
                ? [TaskStatuses::DONE, self::RULE_DEPLOY_DELIVERED] : [TaskStatuses::IN_QA, self::RULE_DEPLOY_PENDING];
        } elseif (! $inSprint && collect(self::READY)->contains(fn (string $ready): bool => self::is($name, $ready))) {
            [$to, $rule] = [TaskStatuses::BACKLOG, self::RULE_READY_WITHOUT_SPRINT];
        } else {
            $to = TaskStatuses::isOfficial($from) ? $from : TaskStatuses::canonical($name);
            $rule = $to === null ? self::RULE_UNKNOWN : ($to === $from ? self::RULE_KEPT : self::RULE_MAP);
            $to ??= $from;
        }
        if ($rule !== self::RULE_UNKNOWN && $inSprint && ! in_array($to, TaskStatuses::SPRINT, true)) {
            return [TaskStatuses::TO_DO, self::RULE_SPRINT, false];
        }

        return [$to, $rule, false];
    }

    /**
     * Carrega os ids das opções globais de status. Com rótulos repetidos, vale a opção ativa.
     */
    private function loadOptionIds(): void
    {
        $this->optionIds = [];
        $options = DB::table('task_field_options')->where('field', 'status')->whereNull('board')->orderBy('id')->get(['id', 'label', 'archived_at'])
            ->sortBy(fn (object $option): bool => $option->archived_at !== null);
        foreach ($options as $option) {
            $this->optionIds[self::key((string) $option->label)] ??= (int) $option->id;
        }
    }

    /**
     * Nome pelo qual as regras conhecem o status: o do id da opção que tem esse rótulo (TaskStatuses::OPTION_IDS), ou o
     * próprio valor quando não há opção conhecida.
     */
    private function legacyName(?string $status): ?string
    {
        $id = $this->optionIds[self::key($status)] ?? null;

        return TaskStatuses::OPTION_IDS[$id] ?? $status;
    }

    /**
     * Tasks cujo histórico de status já passou por "Implementado".
     *
     * @param  list<int>  $taskIds
     * @return array<int, true>
     */
    private function deliveredThroughHistory(array $taskIds): array
    {
        $delivered = [];
        foreach (array_chunk($taskIds, self::CHUNK) as $ids) {
            foreach (DB::table('task_events')->where('field', 'status')->whereIn('task_id', $ids)->get(['task_id', 'to_value']) as $event) {
                $value = json_decode((string) $event->to_value, true);
                if (is_string($value) && self::is($value, 'Implementado')) {
                    $delivered[(int) $event->task_id] = true;
                }
            }
        }

        return $delivered;
    }

    /**
     * Catálogo global de status: as 12 oficiais na ordem do fluxo, com as cores padrão (reaproveitando a linha com o
     * mesmo rótulo); as outras são arquivadas, nunca apagadas. Numa base vazia (sem opções nem tasks) não faz nada.
     *
     * @return array{opcoes_criadas: int, opcoes_arquivadas: int}
     */
    private function migrateCatalog(Carbon $now): array
    {
        $result = ['opcoes_criadas' => 0, 'opcoes_arquivadas' => 0];
        if (! DB::table('task_field_options')->where('field', 'status')->exists() && ! DB::table('tasks')->exists()) {
            return $result;
        }
        $global = DB::table('task_field_options')->where('field', 'status')->whereNull('board')->orderBy('id')->get()
            ->groupBy(fn (object $row): string => self::key((string) $row->label));
        $kept = [];
        foreach (TaskStatuses::OFFICIAL as $position => $label) {
            $existing = $global->get(self::key($label), collect())->sortBy(fn (object $row): bool => $row->archived_at !== null)->values();
            $keep = $existing->firstWhere('label', $label) ?? $existing->first();
            $values = ['label' => $label, 'color' => TaskStatuses::COLORS[$label], 'position' => $position, 'archived_at' => null];
            if ($keep === null) {
                $id = DB::table('task_field_options')->insertGetId(['field' => 'status', 'board' => null, ...$values, 'created_at' => $now, 'updated_at' => $now]);
                $this->backupConfig('task_field_options', $id, null);
                $kept[] = $id;
                $result['opcoes_criadas']++;

                continue;
            }
            $kept[] = (int) $keep->id;
            if ($this->optionValues($keep) !== $values) {
                $this->backupConfig('task_field_options', (int) $keep->id, [...$this->optionValues($keep), 'updated_at' => $keep->updated_at]);
                DB::table('task_field_options')->where('id', $keep->id)->update([...$values, 'updated_at' => $now]);
            }
        }
        $obsolete = DB::table('task_field_options')->where('field', 'status')->whereNull('board')->whereNull('archived_at')->whereNotIn('id', $kept)->get();
        foreach ($obsolete as $option) {
            $this->backupConfig('task_field_options', (int) $option->id, [...$this->optionValues($option), 'updated_at' => $option->updated_at]);
        }
        $result['opcoes_arquivadas'] = DB::table('task_field_options')->whereIn('id', $obsolete->pluck('id'))->update(['archived_at' => $now, 'updated_at' => $now]);

        return $result;
    }

    /**
     * @return array{label: string, color: string|null, position: int, archived_at: string|null}
     */
    private function optionValues(object $option): array
    {
        return ['label' => (string) $option->label, 'color' => $option->color, 'position' => (int) $option->position, 'archived_at' => $option->archived_at];
    }

    /**
     * Guarda o status antigo de cada task que muda. Se a task já tem backup de uma rodada que não foi desfeita, o status
     * original fica e só o destino é atualizado.
     *
     * @param  list<PlannedTask>  $changes
     */
    private function backupTasks(array $changes, Carbon $now): void
    {
        foreach (array_chunk($changes, self::CHUNK) as $chunk) {
            $existing = DB::table(self::TASK_BACKUP)->whereIn('task_id', array_column($chunk, 'id'))->get()->keyBy('task_id');
            $rows = [];
            foreach ($chunk as $task) {
                $row = ['new_status' => $task['to'], 'rule' => $task['rule'], 'archived' => $task['archived'], 'migrated_at' => $now, 'event_cursor' => (int) DB::table('task_events')->where('task_id', $task['id'])->max('id')];
                $previous = $existing->get($task['id']);
                if ($previous === null) {
                    $rows[] = ['task_id' => $task['id'], 'old_status' => $task['from'], ...$row, 'restored_at' => null];
                } else {
                    DB::table(self::TASK_BACKUP)->where('task_id', $task['id'])->update([
                        ...$row, 'restored_at' => null, ...($previous->restored_at !== null ? ['old_status' => $task['from']] : []),
                    ]);
                }
            }
            DB::table(self::TASK_BACKUP)->insert($rows);
        }
    }

    /**
     * Troca o status (sem tocar em updated_at) e grava um evento "migration" por task, no mesmo instante para o lote.
     *
     * @param  list<PlannedTask>  $changes
     */
    private function updateTasks(array $changes, Carbon $now): void
    {
        $changed = array_values(array_filter($changes, fn (array $task): bool => $task['to'] !== $task['from']));
        foreach (collect($changed)->groupBy('to') as $to => $tasks) {
            foreach ($tasks->pluck('id')->chunk(self::CHUNK) as $ids) {
                DB::table('tasks')->whereIn('id', $ids->values()->all())->update(['status' => $to]);
            }
        }
        foreach (array_chunk($changed, self::CHUNK) as $chunk) {
            DB::table('task_events')->insert(array_map(fn (array $task): array => [
                'task_id' => $task['id'], 'user_id' => null, 'field' => 'status',
                'from_value' => json_encode($task['from']), 'to_value' => json_encode($task['to']), 'source' => self::SOURCE, 'occurred_at' => $now,
            ], $chunk));
        }
    }

    /**
     * Tira da sprint quem volta para o Roadmap (Despriorizado), com backup do vínculo e evento do campo de sprints no
     * formato de Task::syncSprints (listas de ids em ordem).
     *
     * @param  list<PlannedTask>  $changes
     */
    private function leaveSprints(array $changes, Carbon $now): int
    {
        $leaving = array_values(array_filter($changes, fn (array $task): bool => $task['leaves_sprint'] && $task['sprints'] !== []));
        foreach ($leaving as $task) {
            $sprints = $task['sprints'];
            sort($sprints);
            $this->backupConfig('sprint_task', $task['id'], $sprints);
            DB::table('sprint_task')->where('task_id', $task['id'])->delete();
        }
        foreach (array_chunk($leaving, self::CHUNK) as $chunk) {
            DB::table('task_events')->insert(array_map(function (array $task) use ($now): array {
                $sprints = $task['sprints'];
                sort($sprints);

                return ['task_id' => $task['id'], 'user_id' => null, 'field' => 'sprints', 'from_value' => json_encode($sprints),
                    'to_value' => json_encode([]), 'source' => self::SOURCE, 'occurred_at' => $now];
            }, $chunk));
        }

        return count($leaving);
    }

    /**
     * Automações: status no gatilho, nas condições e nas ações "alterar campo" pelo DE/PARA; as encadeadas QA - Aprovado
     * → CR - Aguardando e CR - Aprovado → Aguardando Deploy são desligadas; a de Retrabalho passa a disparar quando o
     * status sai de "Em QA" para "Em andamento".
     */
    private function migrateAutomations(): int
    {
        $changed = 0;
        foreach (DB::table('board_automations')->orderBy('id')->get(['id', 'enabled', 'trigger', 'conditions', 'actions', 'updated_at']) as $automation) {
            $trigger = json_decode((string) $automation->trigger, true) ?: [];
            $conditions = json_decode((string) $automation->conditions, true) ?: [];
            $actions = json_decode((string) $automation->actions, true) ?: [];
            $enabled = (bool) $automation->enabled;
            $newTrigger = $trigger;
            $statusTrigger = ($trigger['type'] ?? null) === 'status_changed';
            $targets = $statusTrigger ? (array) ($trigger['to'] ?? []) : [];
            $hits = fn (string $old): bool => collect($targets)->contains(fn (mixed $value): bool => is_string($value) && self::is($this->legacyName($value), $old));
            if ($statusTrigger && collect(self::CHAINED_TRIGGERS)->contains($hits)) {
                $enabled = false;
            }
            if ($statusTrigger && $hits(self::REWORK_TRIGGER)) {
                $newTrigger = ['type' => 'field_changed', 'field' => 'status', 'from' => TaskStatuses::IN_QA, 'to' => TaskStatuses::IN_PROGRESS, 'on_create' => false];
            } elseif ($statusTrigger && isset($trigger['to'])) {
                $newTrigger['to'] = $this->mapStatus($trigger['to']);
            } elseif (($trigger['type'] ?? null) === 'field_changed' && ($trigger['field'] ?? null) === 'status') {
                foreach (['from', 'to'] as $key) {
                    if (array_key_exists($key, $trigger)) {
                        $newTrigger[$key] = $this->mapStatus($trigger[$key]);
                    }
                }
            }
            $map = fn (array $items): array => array_map(fn (mixed $item): mixed => is_array($item) && ($item['field'] ?? null) === 'status' && array_key_exists('value', $item)
                ? [...$item, 'value' => $this->mapStatus($item['value'])] : $item, $items);
            $after = ['trigger' => $newTrigger, 'conditions' => $map($conditions), 'actions' => $map($actions), 'enabled' => $enabled];
            $before = ['trigger' => $trigger, 'conditions' => $conditions, 'actions' => $actions, 'enabled' => (bool) $automation->enabled];
            if ($after === $before) {
                continue;
            }
            $this->backupConfig('board_automations', (int) $automation->id, [...$before, 'updated_at' => $automation->updated_at]);
            DB::table('board_automations')->where('id', $automation->id)->update([
                'trigger' => json_encode($after['trigger'], JSON_UNESCAPED_UNICODE), 'conditions' => json_encode($after['conditions'], JSON_UNESCAPED_UNICODE),
                'actions' => json_encode($after['actions'], JSON_UNESCAPED_UNICODE), 'enabled' => $enabled, 'updated_at' => now(),
            ]);
            $changed++;
        }

        return $changed;
    }

    /**
     * Status nas regras de filtro (também dentro de grupos) pelo DE/PARA. Valor sem destino sai, e a regra (ou o grupo)
     * que fica sem valor sai junto; cada remoção vai para o log.
     *
     * @param  (callable(Builder): mixed)|null  $scope
     */
    private function migrateConfigs(string $table, ?callable $scope = null): int
    {
        $changed = 0;
        $query = DB::table($table)->whereNotNull('config')->orderBy('id');
        if ($scope !== null) {
            $scope($query);
        }
        foreach ($query->get(['id', 'config']) as $row) {
            $config = json_decode((string) $row->config, true);
            if (! is_array($config) || ! is_array($config['filter']['rules'] ?? null)) {
                continue;
            }
            $removed = [];
            $converted = $config;
            $converted['filter']['rules'] = $this->filterRules($config['filter']['rules'], $removed);
            if ($converted === $config) {
                continue;
            }
            if ($removed !== []) {
                Log::warning("Simplificação dos status: {$table} #{$row->id} perdeu status sem destino no filtro.", ['status' => array_values(array_unique($removed))]);
            }
            $this->backupConfig($table, (int) $row->id, $config);
            DB::table($table)->where('id', $row->id)->update(['config' => json_encode($converted, JSON_UNESCAPED_UNICODE)]);
            $changed++;
        }

        return $changed;
    }

    /**
     * @param  array<int, mixed>  $rules
     * @param  list<string>  $removed
     * @return list<mixed>
     */
    private function filterRules(array $rules, array &$removed): array
    {
        $result = [];
        foreach ($rules as $rule) {
            if (is_array($rule) && is_array($rule['rules'] ?? null)) {
                $hadRules = $rule['rules'] !== [];
                $rule['rules'] = $this->filterRules($rule['rules'], $removed);
                if ($hadRules && $rule['rules'] === []) {
                    continue;
                }
            } elseif (is_array($rule) && ($rule['column'] ?? null) === 'status' && array_key_exists('value', $rule)) {
                $values = is_array($rule['value']) ? $rule['value'] : [$rule['value']];
                $mapped = [];
                foreach ($values as $value) {
                    $official = is_string($value) ? TaskStatuses::canonical($this->legacyName($value)) : null;
                    if ($official === null && is_string($value) && $value !== '') {
                        $removed[] = $value;
                    } elseif ($official !== null) {
                        $mapped[] = $official;
                    }
                }
                $mapped = array_values(array_unique($mapped));
                if ($values !== [] && $mapped === []) {
                    continue;
                }
                $rule['value'] = is_array($rule['value']) ? $mapped : ($mapped[0] ?? $rule['value']);
            }
            $result[] = $rule;
        }

        return $result;
    }

    /**
     * Status (ou lista) pelo DE/PARA; nome desconhecido fica como está.
     */
    private function mapStatus(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_values(array_unique(array_map(fn (mixed $item): mixed => $this->mapStatus($item), $value), SORT_REGULAR));
        }

        return is_string($value) && $value !== '' ? (TaskStatuses::canonical($this->legacyName($value)) ?? $value) : $value;
    }

    /**
     * Volta uma linha de configuração; devolve quantos vínculos de sprint foram recriados.
     *
     * @param  array<string, mixed>|list<int>|null  $old
     */
    private function restoreConfig(string $table, int $id, ?array $old, ?object $taskBackup, Carbon $now): int
    {
        if ($table === 'sprint_task') {
            $status = DB::table('tasks')->where('id', $id)->value('status');
            if ($taskBackup === null || $status !== $taskBackup->old_status) {
                return 0;
            }
            $existing = DB::table('sprints')->whereIn('id', $old ?? [])->pluck('id')->all();

            return DB::table('sprint_task')->insertOrIgnore(array_map(fn ($sprint): array => ['sprint_id' => $sprint, 'task_id' => $id], $existing));
        }
        if ($table === 'task_field_options') {
            DB::table($table)->where('id', $id)->update($old === null ? ['archived_at' => $now, 'updated_at' => $now] : $old);

            return 0;
        }
        if ($table === 'board_automations' && $old !== null) {
            DB::table($table)->where('id', $id)->update([
                'trigger' => json_encode($old['trigger'], JSON_UNESCAPED_UNICODE), 'conditions' => json_encode($old['conditions'], JSON_UNESCAPED_UNICODE),
                'actions' => json_encode($old['actions'], JSON_UNESCAPED_UNICODE), 'enabled' => (bool) $old['enabled'], 'updated_at' => $old['updated_at'] ?? $now,
            ]);

            return 0;
        }
        if ($old !== null) {
            DB::table($table)->where('id', $id)->update(['config' => json_encode($old, JSON_UNESCAPED_UNICODE)]);
        }

        return 0;
    }

    /**
     * Guarda o estado anterior de uma linha. Vale o primeiro backup ainda não desfeito (o estado original).
     *
     * @param  array<string, mixed>|list<int>|null  $old
     */
    private function backupConfig(string $table, int $id, ?array $old): void
    {
        $existing = DB::table(self::CONFIG_BACKUP)->where('table_name', $table)->where('row_id', $id)->first();
        $values = ['old_json' => $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE), 'restored_at' => null, 'new_json' => null, 'created_at' => now()];
        if ($existing === null) {
            DB::table(self::CONFIG_BACKUP)->insert(['table_name' => $table, 'row_id' => $id, ...$values]);
        } elseif ($existing->restored_at !== null) {
            DB::table(self::CONFIG_BACKUP)->where('id', $existing->id)->update($values);
        }
    }

    /**
     * Tabelas de backup, criadas fora da transação (no MySQL o DDL faz commit implícito). Não são apagadas na volta.
     */
    private function createBackupTables(): void
    {
        if (! Schema::hasTable(self::TASK_BACKUP)) {
            Schema::create(self::TASK_BACKUP, function (Blueprint $table): void {
                $table->unsignedBigInteger('task_id')->primary();
                $table->string('old_status', 80)->nullable();
                $table->string('new_status', 80)->nullable();
                $table->string('rule', 40);
                $table->boolean('archived')->default(false);
                $table->timestamp('migrated_at');
                $table->unsignedBigInteger('event_cursor')->default(0);
                $table->longText('migration_event_ids')->nullable();
                $table->timestamp('task_updated_at')->nullable();
                $table->timestamp('restored_at')->nullable();
            });
        }
        if (! Schema::hasTable(self::CONFIG_BACKUP)) {
            Schema::create(self::CONFIG_BACKUP, function (Blueprint $table): void {
                $table->id();
                $table->string('table_name', 40);
                $table->unsignedBigInteger('row_id');
                $table->longText('old_json')->nullable();
                $table->longText('new_json')->nullable();
                $table->timestamp('restored_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->unique(['table_name', 'row_id']);
            });
        }
    }

    /**
     * Guarda o estado aplicado para preservar as alteracoes posteriores no rollback.
     *
     * @param  list<PlannedTask>  $changes
     */
    private function captureAppliedState(array $changes): void
    {
        foreach ($changes as $task) {
            $backup = DB::table(self::TASK_BACKUP)->where('task_id', $task['id'])->first();
            $eventIds = DB::table('task_events')->where('task_id', $task['id'])->where('id', '>', $backup->event_cursor)
                ->where('source', self::SOURCE)->pluck('id')->all();
            DB::table(self::TASK_BACKUP)->where('task_id', $task['id'])->update([
                'migration_event_ids' => json_encode($eventIds),
                'event_cursor' => (int) DB::table('task_events')->where('task_id', $task['id'])->max('id'),
                'task_updated_at' => DB::table('tasks')->where('id', $task['id'])->value('updated_at'),
            ]);
        }
        foreach (DB::table(self::CONFIG_BACKUP)->whereNull('restored_at')->whereNull('new_json')->get() as $backup) {
            DB::table(self::CONFIG_BACKUP)->where('id', $backup->id)->update([
                'new_json' => json_encode($this->configState($backup->table_name, (int) $backup->row_id)),
            ]);
        }
    }

    /** Compara mapas sem depender da ordem das chaves; listas e tipos continuam significativos. */
    private function canonicalState(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalState($item);
        }

        return $value;
    }

    /** @return array<string, mixed>|list<int>|null */
    private function configState(string $table, int $id): ?array
    {
        if ($table === 'sprint_task') {
            return DB::table($table)->where('task_id', $id)->orderBy('sprint_id')->pluck('sprint_id')->map(fn ($value): int => (int) $value)->all();
        }
        $row = DB::table($table)->where('id', $id)->first();
        if ($row === null) {
            return null;
        }
        if ($table === 'task_field_options') {
            return [...$this->optionValues($row), 'updated_at' => $row->updated_at];
        }
        if ($table === 'board_automations') {
            return ['trigger' => json_decode($row->trigger, true), 'conditions' => json_decode($row->conditions, true),
                'actions' => json_decode($row->actions, true), 'enabled' => (bool) $row->enabled, 'updated_at' => $row->updated_at];
        }

        return json_decode($row->config, true);
    }

    private static function is(?string $status, string $name): bool
    {
        return self::key($status) === self::key($name);
    }

    private static function key(?string $status): string
    {
        return Str::squish(mb_strtolower(Str::ascii((string) $status)));
    }
}
