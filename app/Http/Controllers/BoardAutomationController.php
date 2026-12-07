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
use Illuminate\Validation\Rule;

/**
 * Automações por quadro da tela Quadros: quem vê o quadro vê a lista; criar, alterar, duplicar e excluir exigem a tela
 * Configurações ou poder editar as tasks do quadro (gate manage-board-automations). A lista traz junto o vocabulário
 * do construtor (BoardAutomationCatalog) com as opções do quadro.
 */
class BoardAutomationController extends Controller
{
    /** Execuções mostradas no registro de uma automação. */
    private const RUNS_LIMIT = 30;

    public function index(Request $request): JsonResponse
    {
        $board = TaskBoard::from($request->validate(['board' => ['required', Rule::enum(TaskBoard::class)]])['board']);
        Gate::authorize('viewAny', [Task::class, $board]);
        $automations = BoardAutomation::query()->where('board', $board->value)->orderBy('position')->orderBy('id')->get();
        $errors = TaskAutomationRun::query()->whereIn('automation_id', $automations->modelKeys())->where('status', TaskAutomationRun::ERROR)
            ->orderByDesc('ran_at')->orderByDesc('id')->get(['automation_id', 'message', 'ran_at'])->unique('automation_id')->keyBy('automation_id');

        return response()->json([
            'board' => $board->value,
            'boardLabel' => $board->label(),
            'canManage' => Gate::allows('manage-board-automations', $board),
            'automations' => $automations->map(fn (BoardAutomation $automation): array => $this->present($automation, $errors->get($automation->id)))->all(),
            'catalog' => BoardAutomationCatalog::forBoard($board),
        ]);
    }

    public function store(BoardAutomationRequest $request): JsonResponse
    {
        $data = $request->automation();
        Gate::authorize('manage-board-automations', $data['board']);
        $automation = BoardAutomation::query()->create([
            ...$data,
            'enabled' => $data['enabled'] ?? true,
            'position' => (int) BoardAutomation::query()->where('board', $data['board'])->max('position') + 1,
            'created_by' => $request->user()->id,
            'runs_count' => 0,
        ]);

        return response()->json(['automation' => $this->present($automation)], 201);
    }

    public function update(BoardAutomationRequest $request, BoardAutomation $boardAutomation): JsonResponse
    {
        Gate::authorize('manage-board-automations', $boardAutomation->board);
        $boardAutomation->update($request->automation());

        return response()->json(['automation' => $this->present($boardAutomation)]);
    }

    /** Cópia desligada logo abaixo da original, para ajustar antes de ligar. */
    public function duplicate(Request $request, BoardAutomation $boardAutomation): JsonResponse
    {
        Gate::authorize('manage-board-automations', $boardAutomation->board);
        $copy = $boardAutomation->replicate(['runs_count', 'last_run_at']);
        $copy->fill([
            'name' => mb_strimwidth($boardAutomation->name.' (cópia)', 0, 120, ''),
            'enabled' => false,
            'runs_count' => 0,
            'position' => (int) BoardAutomation::query()->where('board', $boardAutomation->board->value)->max('position') + 1,
            'created_by' => $request->user()->id,
        ])->save();

        return response()->json(['automation' => $this->present($copy)], 201);
    }

    public function destroy(BoardAutomation $boardAutomation): JsonResponse
    {
        Gate::authorize('manage-board-automations', $boardAutomation->board);
        $boardAutomation->delete();

        return response()->json(['deleted' => true]);
    }

    /** Registro das últimas execuções, com a task (quando ainda existe) e a mensagem de erro. */
    public function runs(BoardAutomation $boardAutomation): JsonResponse
    {
        Gate::authorize('viewAny', [Task::class, $boardAutomation->board]);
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
            'board' => $automation->board->value,
            'name' => $automation->name,
            'enabled' => $automation->enabled,
            'trigger' => (object) $automation->trigger,
            'conditions' => $automation->conditions,
            'actions' => $automation->actions,
            'position' => $automation->position,
            'runsCount' => $automation->runs_count,
            'lastRunAt' => $automation->last_run_at?->toIso8601String(),
            'lastError' => $lastError ? ['message' => $lastError->message, 'ranAt' => $lastError->ran_at->toIso8601String()] : null,
        ];
    }
}
