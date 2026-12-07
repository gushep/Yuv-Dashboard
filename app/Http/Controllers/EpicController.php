<?php

namespace App\Http\Controllers;

use App\Http\Requests\EpicRequest;
use App\Models\Epic;
use App\Models\Task;
use App\TaskAction;
use App\TaskBoard;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Gestão dos épicos próprios do Metrics e o roadmap com a linha do tempo deles. Vincular e desvincular tasks muda o
 * epic_id da task pelo model, e o TaskObserver registra a mudança no histórico.
 */
class EpicController extends Controller
{
    /** Colunas das tasks que o roadmap e o progresso usam. */
    private const TASK_COLUMNS = ['id', 'epic_id', 'monday_item_id', 'name', 'status', 'estimate_hours', 'real_hours', 'archived_at'];

    /**
     * Roadmap próprio: épicos na linha do tempo, lidos das tabelas do Metrics (os dados vêm de index()).
     */
    public function roadmap(Request $request): View
    {
        return view('roadmap-proprio', ['canEdit' => $request->user()->can('update-items')]);
    }

    /**
     * Épicos ativos com progresso e tasks; com "archived=1", também os arquivados.
     */
    public function index(Request $request): JsonResponse
    {
        $epics = Epic::query()
            ->when(! $request->boolean('archived'), fn ($query) => $query->whereNull('archived_at'))
            ->with($this->visibleTaskRelations())
            ->orderByRaw('starts_on is null')->orderBy('starts_on')->orderBy('name')
            ->get();

        return response()->json(['epics' => $epics->map(fn (Epic $epic): array => $this->present($epic))]);
    }

    public function store(EpicRequest $request): JsonResponse
    {
        $epic = Epic::create($request->validated());

        return response()->json(['epic' => $this->present($epic->load($this->visibleTaskRelations()))], 201);
    }

    public function update(EpicRequest $request, Epic $epic): JsonResponse
    {
        $epic->update($request->validated());

        return response()->json(['epic' => $this->present($epic->load($this->visibleTaskRelations()))]);
    }

    public function archive(Epic $epic): JsonResponse
    {
        $epic->update(['archived_at' => $epic->archived_at ?? now()]);

        return response()->json(['epic' => $this->present($epic->load($this->visibleTaskRelations()))]);
    }

    public function unarchive(Epic $epic): JsonResponse
    {
        $epic->update(['archived_at' => null]);

        return response()->json(['epic' => $this->present($epic->load($this->visibleTaskRelations()))]);
    }

    /**
     * Exclui o épico desvinculando antes cada task pelo model, para a saída do épico ficar no histórico da task.
     */
    public function destroy(Epic $epic): JsonResponse
    {
        DB::transaction(function () use ($epic): void {
            $tasks = $epic->tasks()->withTrashed()->get();
            foreach ($tasks as $task) {
                Gate::authorize('update', $task);
            }
            foreach ($tasks as $task) {
                $task->update(['epic_id' => null]);
            }
            $epic->delete();
        });

        return response()->json(['deleted' => true]);
    }

    /**
     * Vincula tasks ao épico (uma task fica em um épico só: vinculá-la aqui a tira do épico anterior).
     */
    public function attachTasks(Request $request, Epic $epic): JsonResponse
    {
        $taskIds = $request->validate([
            'task_ids' => ['required', 'array', 'min:1', 'max:500'],
            'task_ids.*' => ['integer', 'distinct', 'exists:tasks,id'],
        ], ['task_ids.required' => 'Selecione as tasks.', 'task_ids.*.exists' => 'Task não encontrada.'])['task_ids'];

        DB::transaction(function () use ($taskIds, $epic): void {
            $tasks = Task::query()->whereKey($taskIds)->get();
            foreach ($tasks as $task) {
                Gate::authorize('update', $task);
            }
            foreach ($tasks as $task) {
                $task->update(['epic_id' => $epic->id]);
            }
        });

        return response()->json(['epic' => $this->present($epic->load($this->visibleTaskRelations()))]);
    }

    public function detachTask(Epic $epic, Task $task): JsonResponse
    {
        Gate::authorize('update', $task);

        if ((int) $task->epic_id === $epic->id) {
            $task->update(['epic_id' => null]);
        }

        return response()->json(['epic' => $this->present($epic->load($this->visibleTaskRelations()))]);
    }

    /**
     * @return array{tasks: Closure}
     */
    private function visibleTaskRelations(): array
    {
        $visibleBoards = array_filter(TaskBoard::cases(), fn (TaskBoard $board): bool => Gate::allows('task-action', [$board, TaskAction::View]));

        return ['tasks' => fn ($query) => $query->select(self::TASK_COLUMNS)
            ->whereIn('board', array_map(fn (TaskBoard $board): string => $board->value, $visibleBoards))
            ->orderBy('position')->orderBy('id')];
    }

    /**
     * @return array{id: int, name: string, description: ?string, status: ?string, startsOn: ?string, endsOn: ?string, archivedAt: ?string, progress: array{done: int, total: int, percent: int, estimateHours: float, realHours: float}, tasks: list<array{id: int, name: string, status: ?string, estimateHours: ?float, realHours: ?float}>}
     */
    private function present(Epic $epic): array
    {
        return [
            'id' => $epic->id,
            'name' => $epic->name,
            'description' => $epic->description,
            'status' => $epic->status,
            'startsOn' => $epic->starts_on?->toDateString(),
            'endsOn' => $epic->ends_on?->toDateString(),
            'archivedAt' => $epic->archived_at?->toIso8601String(),
            'progress' => $epic->progress(),
            'tasks' => $epic->tasks->whereNull('archived_at')->map(fn (Task $task): array => [
                'id' => $task->id,
                'name' => $task->name,
                'status' => $task->status,
                'estimateHours' => $task->estimate_hours === null ? null : (float) $task->estimate_hours,
                'realHours' => $task->real_hours === null ? null : (float) $task->real_hours,
            ])->values()->all(),
        ];
    }
}
