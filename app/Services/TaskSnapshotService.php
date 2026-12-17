<?php

namespace App\Services;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Support\SprintRules;
use App\Support\TaskStatuses;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dados próprios no contrato usado pelos indicadores. Não consulta nem reaproveita o cache do Monday.
 */
class TaskSnapshotService
{
    public static function enabled(): bool
    {
        return config('metrics.tasks_source', 'monday') === 'metrics';
    }

    /**
     * Linhas das sprints e, para o Planning Poker, o backlog: só as tasks sem sprint no status Backlog (ou num nome
     * antigo que vira Backlog, como "Próx. Sprint"), as prontas para planning.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $tasks = $this->tasks()->where('board', TaskBoard::Tasks)->whereNull('archived_at')->get();
        $linkedNames = $this->linkedNames();
        $taskListUrl = route('screen', ['screen' => 'tarefas'], false);
        $rows = $backlog = $unassignedSupport = [];
        $skipped = 0;
        foreach ($tasks as $task) {
            $row = $this->row($task, $taskListUrl, $linkedNames);
            if ($task->sprints->isEmpty()) {
                $skipped++;
                if (SprintRules::normalize((string) $task->type) === 'suporte') {
                    $unassignedSupport[] = [...$row, 'Sprint' => null];
                } elseif (TaskStatuses::canonical($task->status) === TaskStatuses::BACKLOG) {
                    $backlog[] = [...$row, 'Sprint' => null];
                }

                continue;
            }
            foreach ($task->sprints as $sprint) {
                $rows[] = [...$row, 'Sprint' => $sprint->number];
            }
        }
        $planningCards = $this->tasks()->where('board', TaskBoard::Backlog)->whereNull('archived_at')->doesntHave('sprints')->get();
        foreach ($planningCards as $task) {
            if (TaskStatuses::canonical($task->status) === TaskStatuses::BACKLOG && SprintRules::normalize((string) $task->type) !== 'suporte') {
                $backlog[] = [...$this->row($task, $taskListUrl, $linkedNames), 'Sprint' => null];
            }
        }
        $sprints = Sprint::query()->orderBy('number')->get();
        $options = TaskFieldOption::labelsForFields(['status', 'priority'], TaskBoard::Tasks);
        $snapshot = [
            'source' => 'metrics', 'boardName' => TaskBoard::Tasks->label(), 'fetched' => $tasks->count(),
            'rows' => $rows, 'backlog' => $backlog, 'unassignedSupport' => $unassignedSupport, 'skipped' => $skipped,
            'sprints' => $sprints->filter(fn (Sprint $sprint): bool => $sprint->starts_on !== null && $sprint->ends_on !== null)->values()->map(fn (Sprint $sprint): array => [
                'number' => $sprint->number, 'name' => $sprint->name,
                'start' => $sprint->starts_on?->toDateString(), 'end' => $sprint->ends_on?->toDateString(),
                'source' => 'Cronograma do Metrics', 'completed' => $sprint->isCompleted(),
            ])->all(),
            'sprintItems' => $sprints->mapWithKeys(fn (Sprint $sprint): array => [(string) $sprint->id => $sprint->number])->all(),
            'labels' => [], 'statusOptions' => $options['status'],
            'priorityOptions' => $options['priority'],
        ];
        $snapshot['revision'] = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));

        return [...$snapshot, 'syncedAt' => now()->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public function boardTab(string $tab): array
    {
        $board = $tab === 'backlog' ? TaskBoard::Backlog : TaskBoard::Funnel;
        $linkedNames = $this->linkedNames();
        $taskListUrl = route('screen', ['screen' => 'tarefas'], false);
        $rows = $this->tasks()->where('board', $board)->whereNull('archived_at')->get()->map(fn (Task $task): array => [
            ...$this->row($task, $taskListUrl, $linkedNames), 'Grupo' => '', 'Solicitante' => $task->requester_name ?? '',
            'DataRegistro' => $task->created_at?->toDateString(), 'Origem' => '', 'Esforco' => '',
        ])->all();

        $options = TaskFieldOption::labelsForFields(['status', 'priority'], $board);

        return [
            'configured' => true, 'source' => 'metrics', 'boardId' => $board->value, 'boardName' => $board->label(),
            'rows' => $rows, 'statusOptions' => $options['status'],
            'priorityOptions' => $options['priority'],
            'fields' => ['Status', 'Prioridade', 'Tipo', 'Cliente', 'Responsavel', 'EstH'], 'titles' => [],
            'syncedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * Linhas usadas só na reconstrução histórica: inclui tasks removidas e que mudaram de quadro.
     * Não são enviadas ao navegador como itens atuais.
     *
     * @return list<array<string, mixed>>
     */
    public function historyRows(): array
    {
        $tasks = $this->tasks()->withTrashed()->where(function (Builder $query): void {
            $query->where('board', TaskBoard::Tasks)->orWhereHas('events', fn (Builder $events) => $events->where('field', 'board')->whereJsonContains('from_value', TaskBoard::Tasks->value));
        })->get();
        $taskListUrl = route('screen', ['screen' => 'tarefas'], false);
        $rows = [];
        foreach ($tasks as $task) {
            $row = [...$this->row($task, $taskListUrl), 'CurrentBoard' => $task->board->value, 'Archived' => $task->archived_at !== null, 'Deleted' => $task->trashed()];
            foreach ($task->sprints->isEmpty() ? [0] : $task->sprints->pluck('number') as $number) {
                $rows[] = [...$row, 'Sprint' => (int) $number];
            }
        }

        return $rows;
    }

    /** @return Builder<Task> */
    private function tasks(): Builder
    {
        return Task::query()->with(['assignees:id,name', 'sprints:id,number', 'epic:id,name'])
            ->withExists(['events as has_local_assignee_change' => fn (Builder $events) => $events->where('field', 'assignees')->where('source', 'metrics')])
            ->orderBy('id');
    }

    /** @return array<string, string> */
    private function linkedNames(): array
    {
        return User::query()->whereNotNull('monday_user_id')->get(['name', 'monday_user_id'])
            ->groupBy('monday_user_id')->filter(fn ($users): bool => $users->count() === 1)
            ->map(fn ($users): string => $users->first()->name)->all();
    }

    /**
     * @param  array<string, string>  $linkedNames
     * @return array<string, mixed>
     */
    private function row(Task $task, string $taskListUrl, array $linkedNames = []): array
    {
        $historicalNames = $task->has_local_assignee_change ? [] : $task->historicalAssigneeNames($linkedNames);
        $assigneeNames = $historicalNames ?: $task->assignees->sortBy('id')->map(fn (User $user): string => $user->name)->all();

        return [
            'Id' => (string) $task->id, 'TaskId' => (int) $task->id, 'MondayId' => $task->monday_item_id,
            'Url' => $taskListUrl.'?task='.$task->id,
            'Nome' => (string) $task->name,
            'Responsavel' => implode(', ', $assigneeNames),
            'Status' => $task->status ?? '', 'Prioridade' => $task->priority ?? '', 'Tipo' => $task->type ?? '',
            'Epico' => $task->epic?->name ?? '', 'Planejada' => $task->planned ?? '',
            'Retrabalho' => (bool) $task->rework, 'BugProducao' => (bool) $task->production_bug, 'ValorAgregado' => (bool) $task->new_feature,
            'EstH' => $task->estimate_hours === null ? null : (float) $task->estimate_hours,
            'RealH' => $task->real_hours === null ? null : (float) $task->real_hours,
            'RemainingH' => $task->remaining_hours === null ? null : (float) $task->remaining_hours,
            'Impedimento' => $task->impediment ?? '', 'Modulo' => $task->module ?? '', 'Descricao' => $task->description ?? '', 'Cliente' => $task->client ?? '',
            'CriadoEm' => $task->created_at?->toIso8601String(), 'Links' => $task->demand_id ? [(string) $task->demand_id] : [],
        ];
    }
}
