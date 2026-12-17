<?php

namespace App\Http\Controllers;

use App\Http\Requests\TaskRequest;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Models\TaskFieldOption;
use App\Services\BoardColumns;
use App\Services\TaskFlow;
use App\Services\TaskService;
use App\Support\TaskFilter;
use App\TaskAction;
use App\TaskBoard;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tasks próprias do Metrics (quadro único; a etapa demanda/backlog/execução fica em `board`): listar, ver, criar,
 * editar, levar a demanda para a execução, aprovar/recusar demandas e encaminhar para a Sustentação (TaskFlow, sem
 * cópia), reordenar, duplicar, arquivar e excluir. Cada mudança vira histórico pelo TaskObserver. As gravações e o
 * formato de saída ficam no TaskService, compartilhado com o MCP. Mudar o status de um card em sprint para fora dos
 * status de sprint responde 409 (`leaves_sprint`) até vir `confirm_leave_sprint` = true.
 */
class TaskController extends Controller
{
    /** Campos que a duplicação não copia: vínculo com o Monday, arquivamento e autoria são da task original. */
    private const NOT_DUPLICATED = ['monday_item_id', 'monday_people', 'archived_at', 'created_by'];

    /** Linhas por página do histórico completo (aba Histórico do modal). */
    private const EVENTS_PER_PAGE = 30;

    /**
     * Agrupamentos da tabela da tela Quadros com contador no servidor: a coluna do banco ou a tabela de ligação.
     *
     * @var array<string, array{column?: string, integer?: bool, pivot?: array{string, string, string}}>
     */
    private const GROUPS = [
        'status' => ['column' => 'status'], 'type' => ['column' => 'type'], 'priority' => ['column' => 'priority'],
        'planned' => ['column' => 'planned'], 'board' => ['column' => 'board'], 'client' => ['column' => 'client'],
        'module' => ['column' => 'module'], 'epic' => ['column' => 'epic_id', 'integer' => true],
        'createdBy' => ['column' => 'created_by', 'integer' => true],
        'assignees' => ['pivot' => ['task_user', 'user_id', 'assignees']], 'sprints' => ['pivot' => ['sprint_task', 'sprint_id', 'sprints']],
    ];

    public function __construct(private TaskService $tasks, private BoardColumns $columns) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'board' => ['nullable', Rule::enum(TaskBoard::class)],
            'status' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', 'string', 'max:80'],
            'priority' => ['nullable', 'string', 'max:80'],
            'assignee' => ['nullable', 'integer'],
            'sprint' => ['nullable', 'integer'],
            'epic' => ['nullable', 'integer'],
            'demand' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:200'],
            'archived' => ['nullable', Rule::in(['active', 'only', 'all', '1', '0', 'true', 'false'])],
            'trashed' => ['nullable', 'boolean'],
            'people' => ['nullable', 'array', 'max:100'],
            'people.*' => ['integer'],
            'filter' => ['nullable', 'string', 'max:20000'],
            'group_by' => ['nullable', Rule::in(array_keys(self::GROUPS))],
            'previews' => ['sometimes', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $advanced = $this->advancedFilter($filters['filter'] ?? null);
        // Arquivadas: active (padrão, só as não arquivadas), only ou all; 1/true e 0/false das telas antigas valem only e active.
        $archived = match ((string) ($filters['archived'] ?? 'active')) {
            'only', '1', 'true' => 'only',
            'all' => 'all',
            default => 'active',
        };

        Gate::authorize('viewAny', [Task::class, $filters['board'] ?? null]);
        $visibleBoards = array_filter(TaskBoard::cases(), fn (TaskBoard $board): bool => Gate::allows('task-action', [$board, TaskAction::View]));

        $base = Task::query()
            ->whereIn('board', array_map(fn (TaskBoard $board): string => $board->value, $visibleBoards))
            ->when($request->boolean('trashed'), fn (Builder $query) => $query->onlyTrashed())
            ->when($archived === 'only', fn (Builder $query) => $query->whereNotNull('archived_at'))
            ->when($archived === 'active', fn (Builder $query) => $query->whereNull('archived_at'))
            ->when($filters['board'] ?? null, fn (Builder $query, string $board) => $query->where('board', $board))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($filters['priority'] ?? null, fn (Builder $query, string $priority) => $query->where('priority', $priority))
            ->when($filters['epic'] ?? null, fn (Builder $query, int|string $epic) => $query->where('epic_id', $epic))
            ->when($filters['demand'] ?? null, fn (Builder $query, int|string $demand) => $query->where('demand_id', $demand))
            ->when($filters['assignee'] ?? null, fn (Builder $query, int|string $user) => $query->whereHas('assignees', fn (Builder $q) => $q->whereKey($user)))
            ->when($filters['sprint'] ?? null, fn (Builder $query, int|string $sprint) => $query->whereHas('sprints', fn (Builder $q) => $q->whereKey($sprint)))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $this->search($query, $search))
            ->when($filters['people'] ?? null, fn (Builder $query, array $people) => $query->whereHas('assignees', fn (Builder $q) => $q->whereIn('users.id', $people)))
            ->when($advanced, fn (Builder $query, array $filter) => TaskFilter::apply($query, $filter, $request->user()->id));

        $page = TaskFlow::withDecision(clone $base)
            ->with(['assignees:id,name', 'sprints:id,number,name', 'epic:id,name', 'creator:id,name', 'customValues.column'])
            ->withCount(['comments', 'attachments'])
            ->withSum('timeEntries', 'seconds')
            ->with(['runningTimeEntries' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->orderBy('position')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        $withPreviews = $request->boolean('previews');

        return response()->json([
            'tasks' => collect($page->items())->map(fn (Task $task): array => $this->tasks->present($task, $withPreviews))->all(),
            'pagination' => ['page' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total(), 'lastPage' => $page->lastPage()],
            ...(isset($filters['group_by']) ? ['groups' => $this->groupCounts($base, $filters['group_by'])] : []),
        ]);
    }

    /**
     * Lê o filtro avançado (JSON) da tela Quadros e confere colunas, operadores e valores (App\Support\TaskFilter).
     *
     * @return array{conjunction?: string, rules: list<array<string, mixed>>}|null
     */
    private function advancedFilter(?string $json): ?array
    {
        if ($json === null || trim($json) === '') {
            return null;
        }
        $filter = json_decode($json, true);
        $error = TaskFilter::error($filter);
        if ($error !== null) {
            throw ValidationException::withMessages(['filter' => $error]);
        }

        return $filter['rules'] === [] ? null : $filter;
    }

    /**
     * Quantas tasks de todo o resultado filtrado caem em cada grupo (não só as da página), para o contador de cada
     * grupo da tabela. Responsáveis e sprints contam a task em cada um deles; a chave null é "sem valor".
     *
     * @return list<array{key: string|int|null, count: int}>
     */
    private function groupCounts(Builder $base, string $groupBy): array
    {
        $definition = self::GROUPS[$groupBy];
        if (isset($definition['pivot'])) {
            [$table, $key, $relation] = $definition['pivot'];
            $rows = DB::table($table)->whereIn('task_id', (clone $base)->select('tasks.id'))
                ->selectRaw("{$key} as group_key, count(distinct task_id) as total")->groupBy($key)->get();
            $none = (clone $base)->doesntHave($relation)->count();
            $groups = $rows->map(fn (object $row): array => ['key' => (int) $row->group_key, 'count' => (int) $row->total])->all();

            return $none > 0 ? [...$groups, ['key' => null, 'count' => $none]] : $groups;
        }
        $column = $definition['column'];

        return (clone $base)->toBase()->reorder()->selectRaw("{$column} as group_key, count(*) as total")->groupBy($column)->get()
            ->map(fn (object $row): array => [
                'key' => $row->group_key === null || $row->group_key === '' ? null : (($definition['integer'] ?? false) ? (int) $row->group_key : (string) $row->group_key),
                'count' => (int) $row->total,
            ])
            ->groupBy(fn (array $group): string => (string) $group['key'])
            ->map(fn (Collection $same): array => ['key' => $same->first()['key'], 'count' => (int) $same->sum('count')])
            ->values()->all();
    }

    public function show(Task $task): JsonResponse
    {
        return response()->json(['task' => $this->tasks->detail($task)]);
    }

    /**
     * Histórico completo da task (aba Histórico do modal), do mais recente ao mais antigo, paginado.
     */
    public function events(Request $request, Task $task): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1']]);
        $page = $task->events()->with('user:id,name')->reorder()->latest('occurred_at')->latest('id')->paginate(self::EVENTS_PER_PAGE);

        return response()->json([
            'events' => collect($page->items())->map(fn (TaskEvent $event): array => $this->tasks->presentEvent($event))->all(),
            'pagination' => ['page' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total(), 'lastPage' => $page->lastPage()],
        ]);
    }

    public function store(TaskRequest $request): JsonResponse
    {
        Gate::authorize('create', [Task::class, $request->validated('board')]);
        $task = $this->tasks->create($request->validated(), $request->user());

        return response()->json(['task' => $this->tasks->detail($task)], 201);
    }

    public function update(TaskRequest $request, Task $task): JsonResponse
    {
        if ($request->has('position') && (int) $request->validated('position') !== $task->position) {
            Gate::authorize('move', $task);
        }
        $this->tasks->update($task, $request->validated(), $request->user(), $request->boolean('confirm_leave_sprint'));

        return response()->json(['task' => $this->tasks->detail($task)]);
    }

    /**
     * "Gerar task": leva a própria demanda para a execução, sem sprint e sem cópia (TaskService::generate).
     */
    public function generate(Request $request, Task $task): JsonResponse
    {
        Gate::authorize('create', [Task::class, TaskBoard::Tasks]);
        $this->tasks->ensureIsDemand($task);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:500'],
            'status' => ['sometimes', 'nullable', 'string', 'max:80', $this->optionRule('status', TaskBoard::Tasks)],
        ], ['name.max' => 'O nome deve ter no máximo 500 caracteres.']);
        $generated = $this->tasks->generate($task, $request->user(), $data['name'] ?? null, $data['status'] ?? null);

        return response()->json(['task' => $this->tasks->detail($generated->refresh())]);
    }

    /**
     * Aprova a demanda (TaskFlow::approve): ela mesma vai para a etapa backlog, sem cópia. Exige editar (ou reordenar)
     * a demanda e criar no Backlog (TaskPolicy::derive).
     */
    public function approve(Request $request, Task $task, TaskFlow $flow): JsonResponse
    {
        Gate::authorize('derive', [$task, TaskBoard::Backlog]);
        $flow->approve($task, $request->user());

        return response()->json(['task' => $this->tasks->detail($task->refresh())]);
    }

    /**
     * Recusa a demanda do Funil (TaskFlow::reject) com o motivo, que vira comentário. Exige editar e comentar na demanda.
     */
    public function reject(Request $request, Task $task, TaskFlow $flow): JsonResponse
    {
        Gate::authorize('update', $task);
        Gate::authorize('comment', $task);
        $data = $request->validate(['reason' => ['required', 'string', 'max:5000']], [
            'reason.required' => 'Informe o motivo da recusa.',
            'reason.max' => 'O motivo deve ter no máximo 5.000 caracteres.',
        ]);
        $flow->reject($task, $request->user(), $data['reason']);

        return response()->json(['task' => $this->tasks->detail($task->refresh())]);
    }

    /**
     * Encaminha a solicitação da Triagem para a Sustentação (TaskFlow::forwardToSupport): tipo Suporte, "A fazer" e
     * sprint atual. Mesma permissão de aprovar: editar (ou reordenar) a task e criar tasks (TaskPolicy::derive).
     */
    public function support(Request $request, Task $task, TaskFlow $flow): JsonResponse
    {
        Gate::authorize('derive', [$task, TaskBoard::Tasks]);
        $flow->forwardToSupport($task, $request->user());

        return response()->json(['task' => $this->tasks->detail($task->refresh())]);
    }

    /** Nova ordem das tasks de um quadro: a posição de cada uma é o seu índice na lista. */
    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'board' => ['required', Rule::enum(TaskBoard::class)],
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer', 'distinct'],
        ], [
            'ids.required' => 'Informe a ordem das tasks.',
            'ids.*.distinct' => 'Task repetida na ordem.',
        ]);
        Gate::authorize('task-action', [$data['board'], TaskAction::Move]);
        $found = Task::query()->where('board', $data['board'])->whereIn('id', $data['ids'])->count();
        if ($found !== count($data['ids'])) {
            throw ValidationException::withMessages(['ids' => 'Task não encontrada nesta etapa.']);
        }
        DB::transaction(function () use ($data): void {
            foreach (array_values($data['ids']) as $position => $id) {
                Task::query()->whereKey($id)->update(['position' => $position]);
            }
        });

        return response()->json(['reordered' => count($data['ids'])]);
    }

    /** Cópia dos campos, responsáveis e sprints; histórico, comentários e anexos ficam só na original. */
    public function duplicate(Request $request, Task $task): JsonResponse
    {
        Gate::authorize('create', [Task::class, $task->board]);
        $copy = DB::transaction(function () use ($request, $task): Task {
            $copy = $task->replicate(self::NOT_DUPLICATED);
            $copy->name = mb_substr((string) $task->name, 0, 491).' (cópia)';
            $copy->created_by = $request->user()->id;
            $copy->save();
            $copy->recordEvent('duplicated', null, (int) $task->getKey(), $request->user());
            $copy->syncAssignees($task->assignees()->pluck('users.id')->all(), $request->user());
            $copy->syncSprints($task->sprints()->pluck('sprints.id')->all(), $request->user());
            $this->columns->copyValues($task, $copy);

            return $copy;
        });

        return response()->json(['task' => $this->tasks->detail($copy)], 201);
    }

    public function archive(Task $task): JsonResponse
    {
        return response()->json(['task' => $this->tasks->detail($this->tasks->archive($task))]);
    }

    public function unarchive(Task $task): JsonResponse
    {
        return response()->json(['task' => $this->tasks->detail($this->tasks->unarchive($task))]);
    }

    public function destroy(Task $task): JsonResponse
    {
        $task->delete();

        return response()->json(['deleted' => true]);
    }

    public function restore(Task $task): JsonResponse
    {
        if ($task->trashed()) {
            $task->restore();
        }

        return response()->json(['task' => $this->tasks->detail($task)]);
    }

    /** Busca pelo nome ou pelo cliente; um número também acha a task pelo código. */
    private function search(Builder $query, string $search): Builder
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        return $query->where(function (Builder $q) use ($search, $like): void {
            $q->where('name', 'like', $like)->orWhere('client', 'like', $like);
            if (ctype_digit($search)) {
                $q->orWhere('id', (int) $search);
            }
        });
    }

    /**
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private function optionRule(string $field, TaskBoard $board): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field, $board): void {
            if (! TaskFieldOption::allows($field, $board, is_string($value) ? $value : null)) {
                $fail("O status \"{$value}\" não é uma opção válida.");
            }
        };
    }
}
