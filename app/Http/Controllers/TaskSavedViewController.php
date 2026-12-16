<?php

namespace App\Http\Controllers;

use App\Http\Requests\TaskSavedViewRequest;
use App\Models\TaskSavedView;
use App\Models\TaskViewDraft;
use App\Models\TaskViewPreference;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Visões (abas) da lista única da tela Tarefas. As padrão (da equipe) aparecem para todos, na ordem combinada, e só
 * quem tem "Gerenciar visões padrão" cria, altera, reordena e exclui; os demais podem duplicá-las como pessoais. As
 * pessoais são só de quem criou. A listagem leva também as preferências da pessoa (visão que abre sempre, última
 * usada e a que a tela deve abrir) e os ajustes não salvos de cada visão. Aplicar a visão é no front.
 */
class TaskSavedViewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $visibleBoards = Gate::allows('task-action', TaskAction::View) ? TaskBoard::values() : [];
        $views = TaskSavedView::query()->with('user:id,name')
            ->where(fn (Builder $query) => $query->where('shared', true)
                ->orWhere(fn (Builder $own) => $own->where('user_id', $user->id)->where('shared', false)))
            ->orderByDesc('shared')->orderBy('position')->orderBy('name')->get()
            ->filter(fn (TaskSavedView $view): bool => $this->showsVisibleBoards($view, $visibleBoards))->values();
        $preference = TaskViewPreference::query()->where('user_id', $user->id)->first();
        $drafts = TaskViewDraft::query()->where('user_id', $user->id)->whereIn('task_saved_view_id', $views->pluck('id'))->get();

        return response()->json([
            'views' => $views->map(fn (TaskSavedView $view): array => $this->present($view))->all(),
            'preferences' => [
                'defaultViewId' => $views->contains('id', $preference?->default_view_id) ? $preference->default_view_id : null,
                'lastViewId' => $views->contains('id', $preference?->last_view_id) ? $preference->last_view_id : null,
                'initialViewId' => TaskViewPreference::initialViewId($preference, $views),
            ],
            'drafts' => $drafts->map(fn (TaskViewDraft $draft): array => TaskViewPreferenceController::presentDraft($draft))->all(),
            'canManageDefaultViews' => Gate::allows('manage-default-views'),
        ]);
    }

    public function store(TaskSavedViewRequest $request): JsonResponse
    {
        $shared = (bool) $request->validated('shared', false);
        if ($shared) {
            Gate::authorize('manage-default-views');
        }
        $view = TaskSavedView::create([
            'mode' => 'board', 'filters' => [], ...$request->validated(),
            'board' => null, 'shared' => $shared, 'position' => $this->nextPosition($shared, $request->user()->id),
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['view' => $this->present($view->load('user:id,name'))], 201);
    }

    public function update(TaskSavedViewRequest $request, TaskSavedView $taskSavedView): JsonResponse
    {
        $changes = $request->validated();
        if ($request->has('shared') && (bool) $request->validated('shared') !== $taskSavedView->shared) {
            if ($taskSavedView->shared) {
                throw ValidationException::withMessages(['shared' => 'Uma visão padrão não volta a ser pessoal; duplique-a como pessoal.']);
            }
            Gate::authorize('manage-default-views');
            $changes['position'] = $this->nextPosition(true, $request->user()->id);
        }
        $taskSavedView->update($changes);
        if ($request->hasAny(['config', 'mode', 'filters'])) {
            TaskViewDraft::query()->where('user_id', $request->user()->id)->where('task_saved_view_id', $taskSavedView->id)->delete();
        }

        return response()->json(['view' => $this->present($taskSavedView->load('user:id,name'))]);
    }

    public function destroy(TaskSavedView $taskSavedView): JsonResponse
    {
        $taskSavedView->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Cópia pessoal de uma visão (padrão ou própria), com o modo e a configuração salvos. O nome ganha "(cópia)" e um
     * número, se preciso, para não repetir o de outra visão pessoal da pessoa.
     */
    public function duplicate(Request $request, TaskSavedView $taskSavedView): JsonResponse
    {
        $userId = $request->user()->id;
        $taken = TaskSavedView::query()->where('user_id', $userId)->where('shared', false)->pluck('name')->map(fn (string $name): string => mb_strtolower($name));
        $base = mb_substr($taskSavedView->name, 0, 66).' (cópia)';
        $name = $base;
        for ($number = 2; $taken->contains(mb_strtolower($name)); $number++) {
            $name = "{$base} {$number}";
        }
        $copy = TaskSavedView::create([
            'user_id' => $userId, 'name' => $name, 'board' => null, 'shared' => false, 'position' => $this->nextPosition(false, $userId),
            'mode' => $taskSavedView->mode, 'filters' => $taskSavedView->filters ?? [], 'config' => $taskSavedView->config,
        ]);

        return response()->json(['view' => $this->present($copy->load('user:id,name'))], 201);
    }

    /**
     * Nova ordem das abas (arrastar ou mover): ou só visões padrão (quem gerencia as visões padrão), ou só as visões
     * pessoais de quem pede.
     */
    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'distinct'],
        ]);
        $views = TaskSavedView::query()->whereIn('id', $data['ids'])->get(['id', 'user_id', 'shared']);
        $shared = $views->every(fn (TaskSavedView $view): bool => $view->shared);
        $own = $views->every(fn (TaskSavedView $view): bool => ! $view->shared && $view->user_id === $request->user()->id);
        if ($views->count() !== count($data['ids']) || (! $shared && ! $own)) {
            throw ValidationException::withMessages(['ids' => 'Reordene só as visões padrão ou só as suas visões pessoais.']);
        }
        if ($shared) {
            Gate::authorize('manage-default-views');
        }
        DB::transaction(function () use ($data): void {
            foreach (array_values($data['ids']) as $position => $id) {
                TaskSavedView::query()->whereKey($id)->update(['position' => $position]);
            }
        });

        return response()->json(['reordered' => count($data['ids'])]);
    }

    /** Próxima posição no fim das visões padrão ou das visões pessoais da pessoa. */
    private function nextPosition(bool $shared, int $userId): int
    {
        $query = TaskSavedView::query()->where('shared', $shared)->when(! $shared, fn (Builder $own) => $own->where('user_id', $userId));

        return $query->exists() ? (int) $query->max('position') + 1 : 0;
    }

    /**
     * A visão que filtra só por quadros que a pessoa não vê (condição "Quadro é ..." no filtro "E") não aparece para
     * ela: mostraria sempre uma lista vazia.
     *
     * @param  list<string>  $visibleBoards
     */
    private function showsVisibleBoards(TaskSavedView $view, array $visibleBoards): bool
    {
        $filter = $view->config['filter'] ?? null;
        if (! is_array($filter) || ($filter['conjunction'] ?? 'and') !== 'and') {
            return true;
        }
        foreach ($filter['rules'] ?? [] as $rule) {
            if (($rule['column'] ?? null) === 'board' && ($rule['operator'] ?? null) === 'is'
                && array_intersect((array) ($rule['value'] ?? []), $visibleBoards) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{id: int, name: string, board: ?string, shared: bool, position: int, mode: string, filters: object, config: object, owner: array{id: int, name: string}|null, can: array{edit: bool, delete: bool}, updatedAt: ?string}
     */
    private function present(TaskSavedView $view): array
    {
        return [
            'id' => $view->id,
            'name' => $view->name,
            'board' => $view->board?->value,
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
