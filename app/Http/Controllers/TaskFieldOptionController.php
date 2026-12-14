<?php

namespace App\Http\Controllers;

use App\Models\Epic;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Services\BoardColumns;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * O que a tela Quadros precisa para montar um quadro: as opções de cada campo (as colunas do Kanban são os status), as
 * colunas do quadro (fixas e personalizadas, BoardColumns::screenColumns), o que a pessoa pode fazer em cada quadro, e
 * as pessoas e épicos dos filtros e do formulário de nova task.
 */
class TaskFieldOptionController extends Controller
{
    public function index(Request $request, BoardColumns $columns): JsonResponse
    {
        $filters = $request->validate([
            'board' => ['nullable', Rule::enum(TaskBoard::class)],
            'include_boards' => ['sometimes', 'boolean'],
        ]);
        $includeBoards = $request->boolean('include_boards');
        $visibleBoards = array_values(array_filter(TaskBoard::cases(), fn (TaskBoard $each): bool => Gate::allows('task-action', [$each, TaskAction::View])));
        $defaultBoard = $includeBoards && ! in_array(TaskBoard::Tasks, $visibleBoards, true)
            ? ($visibleBoards[0] ?? TaskBoard::Tasks)
            : TaskBoard::Tasks;
        $board = TaskBoard::from($filters['board'] ?? $defaultBoard->value);
        Gate::authorize('viewAny', [Task::class, $board]);

        $catalog = $this->catalog($board, $columns);
        $boardOptions = [];
        if ($includeBoards) {
            foreach ($visibleBoards as $visibleBoard) {
                $boardOptions[$visibleBoard->value] = [
                    ...($visibleBoard === $board ? $catalog : $this->catalog($visibleBoard, $columns)),
                    'canManageColumns' => Gate::allows('manage-board-columns', $visibleBoard),
                ];
            }
        }

        return response()->json([
            'board' => $board->value,
            'boardLabel' => $board->label(),
            ...$catalog,
            ...($includeBoards ? ['boardOptions' => $boardOptions] : []),
            'can' => $this->permissions($board),
            'boards' => array_map(fn (TaskBoard $each): array => ['value' => $each->value, 'label' => $each->label(), 'can' => $this->permissions($each)], $visibleBoards),
            'canManageSprints' => $request->user()->can('update-items'),
            'canManageColumns' => Gate::allows('manage-board-columns', $board),
            'users' => User::query()->orderBy('name')->get(['id', 'name', 'avatar_updated_at'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'initials' => $user->initials(), 'avatarUrl' => $user->avatarUrl()])->all(),
            'epics' => Epic::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])
                ->map(fn (Epic $epic): array => ['id' => $epic->id, 'name' => $epic->name])->all(),
        ]);
    }

    /** @return array{fields: array, columns: array} */
    private function catalog(TaskBoard $board, BoardColumns $columns): array
    {
        $fields = TaskFieldOption::labelsForFields(TaskFieldOption::FIELDS, $board);

        return ['fields' => $fields, 'columns' => $columns->screenColumns($board, $fields)];
    }

    /**
     * Ações liberadas para a pessoa no quadro, pelo gate `task-action`.
     *
     * @return array<string, bool>
     */
    private function permissions(TaskBoard $board): array
    {
        return collect(TaskAction::cases())->mapWithKeys(fn (TaskAction $action): array => [$action->value => Gate::allows('task-action', [$board, $action])])->all();
    }
}
