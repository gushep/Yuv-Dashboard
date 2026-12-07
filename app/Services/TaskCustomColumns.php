<?php

namespace App\Services;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\TaskCustomValue;
use App\TaskBoard;
use Illuminate\Support\Collection;

/**
 * Colunas personalizadas dos quadros vistas pelo mover entre quadros (TaskBoardMover), pelo serviço das colunas
 * (BoardColumns) e pelos modelos BoardColumn/TaskCustomValue. Cada valor pertence a uma coluna do quadro de origem; ao
 * mover, ele passa para a coluna do destino com o mesmo tipo e a mesma chave ou rótulo equivalente (sem acento e
 * maiúsculas). Sem coluna correspondente, o valor fica guardado na coluna de origem (volta a aparecer se a task voltar)
 * e a prévia avisa. Na prévia e no mapeamento, a coluna é o campo `custom:<chave na origem>`.
 */
class TaskCustomColumns
{
    public const PREFIX = BoardColumn::CUSTOM_PREFIX;

    /** @var array<string, Collection<int, object>> */
    private array $columns = [];

    public function __construct(private BoardColumns $boardColumns) {}

    /** As tabelas das colunas fazem parte do schema; mantido para quem chama. */
    public function available(): bool
    {
        return true;
    }

    public static function isCustom(string $field): bool
    {
        return str_starts_with($field, self::PREFIX);
    }

    public function hasOptions(object $column): bool
    {
        return BoardColumnType::from($column->type)->hasOptions();
    }

    public function isList(object $column): bool
    {
        return BoardColumnType::from($column->type)->isList();
    }

    /**
     * Colunas personalizadas ativas do quadro: {id, board, key, label, type, options: list<{label, color}>}.
     *
     * @return Collection<int, object>
     */
    public function columns(TaskBoard $board): Collection
    {
        return $this->columns[$board->value] ??= $this->boardColumns->customColumns($board)->values()
            ->map(fn (BoardColumn $column): object => (object) [
                'id' => (int) $column->id, 'board' => $board->value, 'key' => $column->key, 'label' => $column->label,
                'type' => $column->type->value, 'options' => $column->options(),
            ]);
    }

    public function column(TaskBoard $board, string $field): ?object
    {
        return $this->columns($board)->firstWhere('key', $this->boardColumns->stripPrefix($field));
    }

    /** Coluna do destino com o mesmo tipo e a mesma chave ou rótulo equivalente. */
    public function destinationFor(object $column, TaskBoard $to): ?object
    {
        $sameType = $this->columns($to)->where('type', $column->type);

        return $sameType->firstWhere('key', $column->key)
            ?? $sameType->first(fn (object $candidate): bool => TaskBoardMover::normalize($candidate->label) === TaskBoardMover::normalize($column->label));
    }

    /**
     * Valores preenchidos das tasks nas colunas do quadro atual de cada uma: [task_id => list<{column, value}>].
     *
     * @param  Collection<int, Task>  $tasks
     * @return array<int, list<array{column: object, value: mixed}>>
     */
    public function values(Collection $tasks): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }
        $byId = [];
        foreach ($tasks->pluck('board')->unique(fn (TaskBoard $board): string => $board->value) as $board) {
            foreach ($this->columns($board) as $column) {
                $byId[$column->id] = $column;
            }
        }
        $boards = $tasks->mapWithKeys(fn (Task $task): array => [$task->id => $task->board->value]);
        $values = [];
        $rows = TaskCustomValue::query()->whereIn('task_id', $tasks->modelKeys())->whereIn('board_column_id', array_keys($byId))->orderBy('id')->get();
        foreach ($rows as $row) {
            $column = $byId[$row->board_column_id];
            if ($column->board === $boards[$row->task_id] && $row->value !== null && $row->value !== '' && $row->value !== []) {
                $values[(int) $row->task_id][] = ['column' => $column, 'value' => $row->value];
            }
        }

        return $values;
    }

    /**
     * Passa o valor da coluna de origem para a do destino (já com o rótulo mapeado) e registra no histórico. Valor
     * vazio remove a linha; sem coluna no destino, nada muda.
     */
    public function transfer(Task $task, object $from, ?object $to, mixed $value): void
    {
        if ($to === null) {
            return;
        }
        $row = TaskCustomValue::query()->where('task_id', $task->id)->where('board_column_id', $from->id)->first();
        $before = $row?->value;
        TaskCustomValue::query()->where('task_id', $task->id)->where('board_column_id', $to->id)->delete();
        if ($value === null || $value === '' || $value === []) {
            $row?->delete();
        } elseif ($row !== null) {
            $row->update(['board_column_id' => $to->id, 'value' => $value, ...$this->boardColumns->searchable(BoardColumnType::from($to->type), $value)]);
        }
        if ($from->key !== $to->key || $before !== $value) {
            $task->recordEvent(self::PREFIX.$to->key, $from->key === $to->key ? $before : null, $value === [] || $value === '' ? null : $value);
        }
    }
}
