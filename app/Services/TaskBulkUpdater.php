<?php

namespace App\Services;

use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Alteração de um campo em várias tasks de uma vez (seleção em massa da tela Tarefas). Cada task passa pelas mesmas
 * regras do PATCH /api/tasks/{task} (TaskService::validate, com as opções e as colunas personalizadas do quadro dela) e
 * pela permissão de editar; a gravação é a do TaskService::update, então o histórico por campo e as automações rodam
 * como numa edição comum. As que não podem ser alteradas ficam de fora com o motivo.
 */
class TaskBulkUpdater
{
    /** Máximo de tasks por pedido. */
    public const MAX_TASKS = 500;

    /** Nos campos de lista: substituir pelo valor, acrescentar os itens ou tirar os itens. */
    public const MODES = ['replace', 'add', 'remove'];

    /** Colunas fixas que não se alteram em massa (o código e o nome são de cada task). */
    private const EXCLUDED = ['id', 'name'];

    /** Campos da API que guardam listas de ids. */
    private const LIST_FIELDS = ['assignees', 'sprints'];

    /** Campos de caixa de seleção: limpar é desmarcar. */
    private const BOOLEAN_FIELDS = ['production_bug', 'rework', 'new_feature'];

    public function __construct(private TaskService $tasks, private BoardColumns $columns) {}

    /** Se o campo (chave da coluna na tela) pode ser alterado em massa. */
    public static function supports(string $field): bool
    {
        if (str_starts_with($field, BoardColumn::CUSTOM_PREFIX)) {
            return strlen($field) > strlen(BoardColumn::CUSTOM_PREFIX);
        }

        return ! in_array($field, self::EXCLUDED, true) && (BoardColumns::SYSTEM[$field][2] ?? null) !== null;
    }

    /**
     * A task de um quadro que a pessoa não pode ver fica de fora com a mesma resposta da que não existe, sem o nome.
     *
     * Mudar o status para fora dos 6 de sprint tiraria da sprint os cards que estão em alguma: sem
     * `$confirmLeaveSprint`, nada é gravado e o pedido é recusado (LeavesSprintException, 409 na API) com as sprints
     * envolvidas; com a confirmação, cada card sai da sprint como na edição de um só (TaskService::update).
     *
     * @param  list<int>  $ids
     * @return array{updated: list<array<string, mixed>>, skipped: list<array{id: int, name: ?string, message: string}>, summary: array{updated: int, skipped: int}}
     *
     * @throws LeavesSprintException
     */
    public function update(array $ids, string $field, mixed $value, string $mode, User $actor, bool $confirmLeaveSprint = false): array
    {
        $found = Task::query()->whereIn('id', $ids)->get()->keyBy('id');
        if (! $confirmLeaveSprint) {
            $this->ensureNoneLeavesSprint($found->only($ids)->all(), $field, $value, $mode, $actor);
        }
        $updated = [];
        $skipped = [];
        foreach ($ids as $id) {
            $task = $found->get($id);
            if ($task === null || ! Gate::forUser($actor)->allows('view', $task)) {
                $skipped[] = ['id' => $id, 'name' => null, 'message' => 'Task não encontrada.'];

                continue;
            }
            if (! Gate::forUser($actor)->allows('update', $task)) {
                $skipped[] = ['id' => $id, 'name' => $task->name, 'message' => 'Você não tem permissão para editar esta task.'];

                continue;
            }
            try {
                $data = $this->tasks->validate($this->input($task, $field, $value, $mode), $task);
            } catch (ValidationException $exception) {
                $skipped[] = ['id' => $id, 'name' => $task->name, 'message' => collect($exception->errors())->flatten()->first() ?? 'Valor inválido.'];

                continue;
            }
            $this->tasks->update($task, $data, $actor, $confirmLeaveSprint);
            $updated[] = $this->tasks->present($task->refresh());
        }

        return ['updated' => $updated, 'skipped' => $skipped, 'summary' => ['updated' => count($updated), 'skipped' => count($skipped)]];
    }

    /**
     * Recusa o pedido inteiro, antes de gravar, quando ele tiraria de sprint algum card que a pessoa pode editar.
     *
     * @param  array<int, Task>  $tasks
     *
     * @throws LeavesSprintException
     */
    private function ensureNoneLeavesSprint(array $tasks, string $field, mixed $value, string $mode, User $actor): void
    {
        if (str_starts_with($field, BoardColumn::CUSTOM_PREFIX) || BoardColumns::SYSTEM[$field][2] !== 'status') {
            return;
        }
        $leaving = [];
        foreach ($tasks as $task) {
            if (Gate::forUser($actor)->allows('view', $task) && Gate::forUser($actor)->allows('update', $task)) {
                $sprints = $this->tasks->sprintsLeftByStatus($task, $this->input($task, $field, $value, $mode));
                if ($sprints !== []) {
                    $leaving[] = $sprints;
                }
            }
        }
        if ($leaving !== []) {
            $count = count($leaving);
            $sprints = array_values(array_unique(array_merge(...$leaving)));
            $cards = $count === 1 ? '1 card está' : "{$count} cards estão";

            throw new LeavesSprintException((string) $value, $sprints, "{$cards} em sprint (".implode(', ', $sprints)."). O status “{$value}” não é de sprint: confirme para tirar ".($count === 1 ? 'o card' : 'os cards').' da sprint e mudar o status.');
        }
    }

    /**
     * Corpo do PATCH equivalente para a task: nulo limpa (desmarca a caixa, esvazia a lista); nas listas (responsáveis,
     * sprints, etiquetas e pessoas), adicionar e remover partem dos itens que a task já tem. Os demais valores, inclusive
     * objetos como o período {from, to} da Timeline, vão como vieram.
     *
     * @return array<string, mixed>
     */
    private function input(Task $task, string $field, mixed $value, string $mode): array
    {
        if (str_starts_with($field, BoardColumn::CUSTOM_PREFIX)) {
            $key = substr($field, strlen(BoardColumn::CUSTOM_PREFIX));
            if (! $this->columns->customColumns()->get($key)?->type->isList()) {
                return ['custom' => [$key => $value]];
            }
            $current = $this->columns->valuesOf($task)[$key] ?? null;

            return ['custom' => [$key => $this->merge((array) $current, $value, $mode)]];
        }
        $api = BoardColumns::SYSTEM[$field][2];
        if (in_array($api, self::LIST_FIELDS, true)) {
            $current = $api === 'assignees' ? $task->assignees()->pluck('users.id')->all() : $task->sprints()->pluck('sprints.id')->all();

            return [$api => $this->merge($current, $value, $mode)];
        }
        if ($value === null && in_array($api, self::BOOLEAN_FIELDS, true)) {
            return [$api => false];
        }

        return [$api => $value];
    }

    /**
     * @param  list<mixed>  $current
     * @return list<mixed>
     */
    private function merge(array $current, mixed $value, string $mode): array
    {
        $items = $value === null ? [] : (is_array($value) ? array_values($value) : [$value]);

        return match ($mode) {
            'add' => array_values(array_unique([...$current, ...$items], SORT_REGULAR)),
            'remove' => array_values(array_filter($current, fn (mixed $item): bool => ! in_array($item, $items, false))),
            default => $items,
        };
    }
}
