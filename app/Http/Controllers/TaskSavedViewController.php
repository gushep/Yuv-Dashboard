<?php

namespace App\Http\Controllers;

use App\Http\Requests\TaskSavedViewRequest;
use App\Models\Task;
use App\Models\TaskSavedView;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Visualizações (abas) da tela Quadros. As compartilhadas aparecem para todos que veem o quadro, na ordem das abas, e só
 * quem pode editar o quadro cria, altera, reordena e exclui. As pessoais continuam só de quem criou. Aplicar a visão é
 * no front: a tela restaura o modo, os filtros e a configuração guardados.
 */
class TaskSavedViewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $board = $request->validate(['board' => ['nullable', Rule::enum(TaskBoard::class)]])['board'] ?? null;
        $visibleBoards = array_map(fn (TaskBoard $each): string => $each->value,
            array_filter(TaskBoard::cases(), fn (TaskBoard $each): bool => Gate::allows('task-action', [$each, TaskAction::View])));
        $views = TaskSavedView::query()->with('user:id,name')
            ->where(fn (Builder $query) => $query->where('user_id', $request->user()->id)
                ->orWhere(fn (Builder $shared) => $shared->where('shared', true)->whereIn('board', $visibleBoards)))
            ->when($board, fn (Builder $query, string $value) => $query->where('board', $value))
            ->orderByDesc('shared')->orderBy('position')->orderBy('name')->get();

        return response()->json(['views' => $views->map(fn (TaskSavedView $view): array => $this->present($view))->all()]);
    }

    public function store(TaskSavedViewRequest $request): JsonResponse
    {
        $board = $request->validated('board');
        Gate::authorize('viewAny', [Task::class, $board]);
        $shared = (bool) $request->validated('shared', false);
        if ($shared) {
            $this->authorizeSharing($board);
        }
        $position = $shared ? (int) TaskSavedView::query()->where('board', $board)->where('shared', true)->max('position') + 1 : 0;
        $view = TaskSavedView::create([
            'mode' => 'board', 'filters' => [], ...$request->validated(),
            'shared' => $shared, 'position' => $position, 'user_id' => $request->user()->id,
        ]);

        return response()->json(['view' => $this->present($view->load('user:id,name'))], 201);
    }

    public function update(TaskSavedViewRequest $request, TaskSavedView $taskSavedView): JsonResponse
    {
        if ($request->has('board')) {
            Gate::authorize('viewAny', [Task::class, $request->validated('board')]);
        }
        if ($request->has('shared') && (bool) $request->validated('shared') !== $taskSavedView->shared) {
            if ($taskSavedView->shared) {
                throw ValidationException::withMessages(['shared' => 'Uma visão compartilhada não volta a ser pessoal; crie uma visão pessoal com os mesmos filtros.']);
            }
            $this->authorizeSharing($request->validated('board', $taskSavedView->board->value));
        }
        if ($taskSavedView->shared && $request->has('board')) {
            $this->authorizeSharing($request->validated('board'));
        }
        $taskSavedView->update($request->validated());

        return response()->json(['view' => $this->present($taskSavedView->load('user:id,name'))]);
    }

    public function destroy(TaskSavedView $taskSavedView): JsonResponse
    {
        $taskSavedView->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Nova ordem das abas compartilhadas do quadro (arrastar as abas), para quem pode editar o quadro.
     */
    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'board' => ['required', Rule::enum(TaskBoard::class)],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'distinct'],
        ]);
        $this->authorizeSharing($data['board']);
        $found = TaskSavedView::query()->where('board', $data['board'])->where('shared', true)->whereIn('id', $data['ids'])->count();
        if ($found !== count($data['ids'])) {
            throw ValidationException::withMessages(['ids' => 'Visão compartilhada não encontrada neste quadro.']);
        }
        DB::transaction(function () use ($data): void {
            foreach (array_values($data['ids']) as $position => $id) {
                TaskSavedView::query()->whereKey($id)->update(['position' => $position]);
            }
        });

        return response()->json(['reordered' => count($data['ids'])]);
    }

    /** Abas compartilhadas valem para todo o quadro: exigem poder editar o quadro. */
    private function authorizeSharing(TaskBoard|string $board): void
    {
        Gate::authorize('task-action', [$board, TaskAction::Edit]);
    }

    /**
     * @return array{id: int, name: string, board: string, shared: bool, position: int, mode: string, filters: object, config: object, owner: array{id: int, name: string}|null, can: array{edit: bool, delete: bool}, updatedAt: ?string}
     */
    private function present(TaskSavedView $view): array
    {
        return [
            'id' => $view->id,
            'name' => $view->name,
            'board' => $view->board->value,
            'shared' => $view->shared,
            'position' => $view->position,
            'mode' => $view->mode,
            'filters' => (object) array_filter($view->filters ?? [], fn (mixed $value): bool => $value !== null && $value !== ''),
            'config' => (object) ($view->config ?? []),
            'owner' => $view->user ? ['id' => $view->user->id, 'name' => $view->user->name] : null,
            'can' => ['edit' => Gate::allows('update', $view), 'delete' => Gate::allows('delete', $view)],
            'updatedAt' => $view->updated_at?->toIso8601String(),
        ];
    }
}
