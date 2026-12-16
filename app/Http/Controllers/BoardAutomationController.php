<?php

namespace App\Http\Controllers;

use App\Http\Requests\BoardAutomationRequest;
use App\Models\BoardAutomation;
use App\Models\Task;
use App\Models\TaskAutomationRun;
use App\Support\BoardAutomationCatalog;
use App\TaskBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Automações das tasks (lista única): quem vê as tasks vê todas as regras; criar, alterar, duplicar e excluir exigem a
 * tela Configurações ou poder editar as tasks (gate manage-board-automations). A lista traz junto o vocabulário do
 * construtor (BoardAutomationCatalog). A coluna `board` da regra só guarda onde a task nasce no gatilho "uma task for
 * criada"; nos demais gatilhos ela fica em `tarefas`.
 */
class BoardAutomationController extends Controller
{
    /** Execuções mostradas no registro de uma automação. */
    private const RUNS_LIMIT = 30;

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', [Task::class, TaskBoard::Tasks]);
        $automations = BoardAutomation::query()->orderBy('position')->orderBy('id')->get();
        $errors = TaskAutomationRun::query()->whereIn('automation_id', $automations->modelKeys())->where('status', TaskAutomationRun::ERROR)
            ->orderByDesc('ran_at')->orderByDesc('id')->get(['automation_id', 'message', 'ran_at'])->unique('automation_id')->keyBy('automation_id');

        return response()->json([
            'canManage' => Gate::allows('manage-board-automations'),
            'automations' => $automations->map(fn (BoardAutomation $automation): array => $this->present($automation, $errors->get($automation->id)))->all(),
            'catalog' => BoardAutomationCatalog::builder(),
        ]);
    }

    public function store(BoardAutomationRequest $request): JsonResponse
    {
        Gate::authorize('manage-board-automations');
        $data = $request->automation();
        $automation = BoardAutomation::query()->create([
            ...$data,
            'enabled' => $data['enabled'] ?? true,
            'position' => (int) BoardAutomation::query()->max('position') + 1,
            'created_by' => $request->user()->id,
            'runs_count' => 0,
        ]);

        return response()->json(['automation' => $this->present($automation)], 201);
    }

    public function update(BoardAutomationRequest $request, BoardAutomation $boardAutomation): JsonResponse
    {
        Gate::authorize('manage-board-automations');
        $boardAutomation->update($request->automation());

        return response()->json(['automation' => $this->present($boardAutomation)]);
    }

    /** Cópia desligada logo abaixo da original, para ajustar antes de ligar. */
    public function duplicate(Request $request, BoardAutomation $boardAutomation): JsonResponse
    {
        Gate::authorize('manage-board-automations');
        $copy = $boardAutomation->replicate(['runs_count', 'last_run_at']);
        $copy->fill([
            'name' => mb_strimwidth($boardAutomation->name.' (cópia)', 0, 120, ''),
            'enabled' => false,
            'runs_count' => 0,
            'position' => (int) BoardAutomation::query()->max('position') + 1,
            'created_by' => $request->user()->id,
        ])->save();

        return response()->json(['automation' => $this->present($copy)], 201);
    }

    public function destroy(BoardAutomation $boardAutomation): JsonResponse
    {
        Gate::authorize('manage-board-automations');
        $boardAutomation->delete();

        return response()->json(['deleted' => true]);
    }

    /** Registro das últimas execuções, com a task (quando ainda existe) e a mensagem de erro. */
    public function runs(BoardAutomation $boardAutomation): JsonResponse
    {
        Gate::authorize('viewAny', [Task::class, TaskBoard::Tasks]);
        $runs = $boardAutomation->runs()->with('task:id,name,deleted_at')->orderByDesc('ran_at')->orderByDesc('id')->limit(self::RUNS_LIMIT)->get();

        return response()->json(['runs' => $runs->map(fn (TaskAutomationRun $run): array => [
            'id' => $run->id,
            'status' => $run->status,
            'message' => $run->message,
            'task' => $run->task ? ['id' => $run->task->id, 'name' => $run->task->name] : null,
            'ranAt' => $run->ran_at->toIso8601String(),
        ])->all()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(BoardAutomation $automation, ?TaskAutomationRun $lastError = null): array
    {
        return [
            'id' => $automation->id,
            'name' => $automation->name,
            'enabled' => $automation->enabled,
            'trigger' => (object) BoardAutomationCatalog::presentTrigger($automation),
            'conditions' => $automation->conditions,
            'actions' => $automation->actions,
            'position' => $automation->position,
            'runsCount' => $automation->runs_count,
            'lastRunAt' => $automation->last_run_at?->toIso8601String(),
            'lastError' => $lastError ? ['message' => $lastError->message, 'ranAt' => $lastError->ran_at->toIso8601String()] : null,
        ];
    }
}
