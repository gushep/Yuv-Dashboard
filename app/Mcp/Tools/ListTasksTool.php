<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Lista as tasks próprias dos quadros que a pessoa pode ver, com os filtros da API (quadro, status, tipo, prioridade,
 * responsável, sprint, épico, demanda, busca e arquivadas). Só leitura.
 */
#[Name('list-tasks')]
#[Description('Lista as tasks do Metrics (Funil de Demandas, Backlog e Tarefas) dos quadros que a pessoa pode ver, na ordem do quadro, com taskId, campos, responsáveis, sprints e épico. Filtre por quadro (funil, backlog, tarefas), status, tipo, prioridade, responsável (id), sprint (número), épico (id), demanda de origem (taskId), busca no nome/cliente e arquivadas. Use card-details com o taskId para o detalhe com histórico.')]
#[IsReadOnly]
class ListTasksTool extends OwnTaskTool
{
    private const DEFAULT_LIMIT = 100;

    protected function action(): TaskAction
    {
        return TaskAction::View;
    }

    protected function run(Request $request, User $user): array
    {
        $filters = $request->validate([
            'board' => ['nullable', Rule::enum(TaskBoard::class)],
            'status' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', 'string', 'max:80'],
            'priority' => ['nullable', 'string', 'max:80'],
            'assignee' => ['nullable', 'integer'],
            'sprint' => ['nullable', 'integer', 'min:1'],
            'epic' => ['nullable', 'integer'],
            'demand' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:200'],
            'archived' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'between:1,500'],
        ], ['board.enum' => 'Informe o quadro: funil, backlog ou tarefas.']);
        if (isset($filters['board'])) {
            OwnTasks::authorize($user, 'viewAny', [Task::class, TaskBoard::from($filters['board'])]);
        }
        $visible = array_map(fn (TaskBoard $board): string => $board->value, array_filter(TaskBoard::cases(), fn (TaskBoard $board): bool => $user->can('task-action', [$board, TaskAction::View])));
        $sprintId = isset($filters['sprint']) ? (Sprint::query()->where('number', $filters['sprint'])->value('id') ?? 0) : null;

        $query = Task::query()
            ->whereIn('board', $visible)
            ->with(['assignees:id,name', 'sprints:id,number,name', 'epic:id,name'])
            ->withCount(['comments', 'attachments'])
            ->when(! empty($filters['archived']), fn (Builder $q) => $q->whereNotNull('archived_at'), fn (Builder $q) => $q->whereNull('archived_at'))
            ->when($filters['board'] ?? null, fn (Builder $q, string $board) => $q->where('board', $board))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($filters['priority'] ?? null, fn (Builder $q, string $priority) => $q->where('priority', $priority))
            ->when($filters['epic'] ?? null, fn (Builder $q, int $epic) => $q->where('epic_id', $epic))
            ->when($filters['demand'] ?? null, fn (Builder $q, int $demand) => $q->where('demand_id', $demand))
            ->when($filters['assignee'] ?? null, fn (Builder $q, int $assignee) => $q->whereHas('assignees', fn (Builder $a) => $a->whereKey($assignee)))
            ->when($sprintId !== null, fn (Builder $q) => $q->whereHas('sprints', fn (Builder $s) => $s->whereKey($sprintId)))
            ->when($filters['search'] ?? null, fn (Builder $q, string $search) => $q->where(function (Builder $inner) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $inner->where('name', 'like', $like)->orWhere('client', 'like', $like);
                if (ctype_digit($search)) {
                    $inner->orWhere('id', (int) $search)->orWhere('monday_item_id', $search);
                }
            }))
            ->orderBy('board')->orderBy('position')->orderBy('id');
        $total = (clone $query)->count();
        $service = app(TaskService::class);

        return [
            'total' => $total,
            'tasks' => $query->limit((int) ($filters['limit'] ?? self::DEFAULT_LIMIT))->get()
                ->map(fn (Task $task): array => ['taskId' => $task->id, ...$service->present($task), 'url' => OwnTasks::link($task)])->all(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'board' => $schema->string()->enum(TaskBoard::values())->description('Quadro: funil, backlog ou tarefas. Sem informar, todos os que a pessoa vê.'),
            'status' => $schema->string()->description('Status exato (ex.: Em andamento).'),
            'type' => $schema->string()->description('Tipo exato.'),
            'priority' => $schema->string()->description('Prioridade exata.'),
            'assignee' => $schema->integer()->description('Id da pessoa responsável (de task-options).'),
            'sprint' => $schema->integer()->description('Número da sprint (ex.: 20).'),
            'epic' => $schema->integer()->description('Id do épico.'),
            'demand' => $schema->integer()->description('taskId da demanda de origem: lista as tasks geradas a partir dela.'),
            'search' => $schema->string()->description('Busca no nome ou no cliente; um número também acha pelo taskId ou pelo id do card no Monday.'),
            'archived' => $schema->boolean()->description('true lista só as arquivadas.'),
            'limit' => $schema->integer()->description('Máximo de tasks (padrão 100, até 500).'),
        ];
    }
}
