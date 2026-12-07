<?php

namespace App\Services;

use App\Models\BoardFieldMapping;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Mover tasks de um quadro para outro comparando as colunas, como o "mover para o quadro" do Monday: para cada campo com
 * opções por quadro (status, tipo, prioridade, planejada) o valor atual é comparado com as opções do destino. A ordem de
 * resolução é: mapeamento informado na hora > mapeamento salvo do par de quadros (BoardFieldMapping) > mesmo rótulo >
 * rótulo equivalente (sem diferenciar acento e maiúsculas) > sem correspondência (mantém o texto ou limpa o campo).
 * O histórico de cada task vem do TaskObserver (autor = pessoa logada).
 */
class TaskBoardMover
{
    /** Máximo de tasks por prévia ou movimento em massa. */
    public const MAX_TASKS = 500;

    /** Como cada valor chega ao destino. */
    public const EQUAL = 'equal';

    public const EQUIVALENT = 'equivalent';

    public const SAVED = 'saved';

    public const MISSING = 'missing';

    public const FREE = 'free';

    /** Campos de opção e o nome mostrado. */
    public const FIELD_LABELS = ['status' => 'Status', 'type' => 'Tipo', 'priority' => 'Prioridade', 'planned' => 'Planejada'];

    /**
     * Campos que só são usados em alguns quadros: ao mover para outro quadro, ficam guardados na task, mas a tela de lá
     * não os usa.
     *
     * @var array<string, array{label: string, boards: list<TaskBoard>}>
     */
    private const BOARD_ONLY = [
        'sprints' => ['label' => 'Sprints', 'boards' => [TaskBoard::Tasks]],
        'real_hours' => ['label' => 'Tempo real', 'boards' => [TaskBoard::Tasks]],
        'remaining_hours' => ['label' => 'Tempo restante revisado', 'boards' => [TaskBoard::Tasks]],
        'requester' => ['label' => 'Solicitante', 'boards' => [TaskBoard::Funnel]],
    ];

    /** @var array<string, array<string, array<string, ?string>>> mapeamentos salvos por par "origem>destino" */
    private array $saved = [];

    /** @var array<string, list<array{label: string, color: ?string}>> opções do destino por campo */
    private array $options = [];

    public function __construct(private TaskService $tasks, private TaskCustomColumns $custom) {}

    /**
     * Prévia do movimento: por campo, cada valor atual das tasks e como ele chega ao destino; campos que só valem num
     * quadro; e, por task, se a pessoa pode movê-la.
     *
     * @param  list<int>  $ids
     * @return array{to: string, toLabel: string, fields: list<array<string, mixed>>, boardOnly: list<array<string, mixed>>, tasks: list<array<string, mixed>>}
     */
    public function preview(array $ids, TaskBoard $to, User $actor): array
    {
        $found = $this->load($ids);
        $rows = [];
        $movable = new EloquentCollection;
        foreach ($ids as $id) {
            $task = $found->get($id);
            [$reason, $message] = $this->blocker($task, $to, $actor);
            if ($task !== null && $reason !== 'not_found') {
                $rows[] = ['id' => $task->id, 'name' => $task->name, 'board' => $task->board->value, 'boardLabel' => $task->board->label(), 'allowed' => $reason === null, 'reason' => $reason, 'message' => $message];
            } else {
                $rows[] = ['id' => $id, 'name' => null, 'board' => null, 'boardLabel' => null, 'allowed' => false, 'reason' => $reason, 'message' => $message];
            }
            if ($task !== null && $reason === null) {
                $movable->push($task);
            }
        }

        [$customFields, $customUnmatched] = $this->customPreview($movable, $to);

        return [
            'to' => $to->value,
            'toLabel' => $to->label(),
            'fields' => [...array_map(fn (string $field): array => $this->fieldPreview($field, $movable, $to), TaskFieldOption::FIELDS), ...$customFields],
            'boardOnly' => [...$this->boardOnly($movable, $to), ...$customUnmatched],
            'tasks' => $rows,
        ];
    }

    /**
     * Move as tasks para o quadro, aplicando o mapeamento. Tasks sem permissão, inexistentes ou já no destino são puladas
     * com o motivo.
     *
     * @param  list<int>  $ids
     * @param  array<string, array<string, ?string>>  $mapping  campo => [valor na origem => valor no destino]
     * @return array{moved: list<array<string, mixed>>, skipped: list<array{id: int, name: ?string, reason: string, message: string}>, summary: array{moved: int, skipped: int}}
     */
    public function move(array $ids, TaskBoard $to, array $mapping, bool $keepUnmapped, User $actor): array
    {
        $found = $this->load($ids);
        $moved = [];
        $skipped = [];
        foreach ($ids as $id) {
            $task = $found->get($id);
            [$reason, $message] = $this->blocker($task, $to, $actor);
            if ($reason !== null) {
                $skipped[] = ['id' => $id, 'name' => $reason === 'not_found' ? null : $task?->name, 'reason' => $reason, 'message' => $message];

                continue;
            }
            DB::transaction(function () use ($task, $to, $mapping, $keepUnmapped): void {
                $changes = [];
                foreach (TaskFieldOption::FIELDS as $field) {
                    $value = $task->{$field};
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $resolved = $this->resolve($field, (string) $value, $task->board, $to, $mapping[$field] ?? []);
                    $target = $resolved['match'] === self::MISSING ? ($keepUnmapped ? $value : null) : $resolved['target'];
                    if ($target !== $value) {
                        $changes[$field] = $target;
                    }
                }
                $this->moveCustomValues($task, $to, $mapping, $keepUnmapped);
                $task->update([...$changes, 'board' => $to, 'position' => $this->tasks->nextPosition($to)]);
            });
            $moved[] = $this->tasks->present($task->refresh());
        }

        return ['moved' => $moved, 'skipped' => $skipped, 'summary' => ['moved' => count($moved), 'skipped' => count($skipped)]];
    }

    /**
     * Como um valor chega ao destino. `target` é o valor gravado (null limpa o campo); em "missing" vem a sugestão.
     *
     * @param  array<string, ?string>  $explicit  mapeamento informado na hora para o campo
     * @return array{match: string, target: ?string, suggestion: ?string}
     */
    public function resolve(string $field, string $value, TaskBoard $from, TaskBoard $to, array $explicit = []): array
    {
        $labels = array_column($this->destinationOptions($field, $from, $to), 'label');
        if (array_key_exists($value, $explicit)) {
            $target = $explicit[$value] === '' ? null : $explicit[$value];

            return ['match' => $target === $value && in_array($value, $labels, true) ? self::EQUAL : self::SAVED, 'target' => $target, 'suggestion' => null];
        }
        $saved = $this->savedFor($from, $to)[$field] ?? [];
        if (array_key_exists($value, $saved) && ($saved[$value] === null || $labels === [] || in_array($saved[$value], $labels, true))) {
            return ['match' => self::SAVED, 'target' => $saved[$value], 'suggestion' => null];
        }
        if ($labels === []) {
            return ['match' => self::FREE, 'target' => $value, 'suggestion' => null];
        }
        if (in_array($value, $labels, true)) {
            return ['match' => self::EQUAL, 'target' => $value, 'suggestion' => null];
        }
        $normalized = self::normalize($value);
        foreach ($labels as $label) {
            if (self::normalize($label) === $normalized) {
                return ['match' => self::EQUIVALENT, 'target' => $label, 'suggestion' => null];
            }
        }

        return ['match' => self::MISSING, 'target' => null, 'suggestion' => $this->suggest($value, $labels)];
    }

    /**
     * Opções do campo no destino: as do campo fixo ou as da coluna personalizada correspondente (`custom:<chave>`).
     *
     * @return list<array{label: string, color: ?string}>
     */
    public function destinationOptions(string $field, TaskBoard $from, TaskBoard $to): array
    {
        if (! TaskCustomColumns::isCustom($field)) {
            return $this->optionsFor($field, $to);
        }
        $column = $this->custom->column($from, $field);
        $destination = $column ? $this->custom->destinationFor($column, $to) : null;

        return $destination?->options ?? [];
    }

    /**
     * Campo aceito no mapeamento: os de opção por quadro e as colunas personalizadas com opções do quadro de origem.
     */
    public function mappable(string $field, ?TaskBoard $from = null): bool
    {
        if (in_array($field, TaskFieldOption::FIELDS, true)) {
            return true;
        }
        if (! TaskCustomColumns::isCustom($field)) {
            return false;
        }
        $boards = $from ? [$from] : TaskBoard::cases();

        return collect($boards)->contains(fn (TaskBoard $board): bool => ($column = $this->custom->column($board, $field)) !== null && $this->custom->hasOptions($column));
    }

    /**
     * O valor pode ser gravado no campo no destino: opção do campo fixo, ou opção da coluna personalizada
     * correspondente vinda de algum quadro de origem (sem opções, qualquer valor).
     */
    public function allowsTarget(string $field, TaskBoard $to, string $value, ?TaskBoard $from = null): bool
    {
        if (! TaskCustomColumns::isCustom($field)) {
            return TaskFieldOption::allows($field, $to, $value);
        }
        foreach ($from ? [$from] : TaskBoard::cases() as $board) {
            if ($board === $to || $this->custom->column($board, $field) === null) {
                continue;
            }
            $labels = array_column($this->destinationOptions($field, $board, $to), 'label');
            if ($labels === [] || in_array($value, $labels, true)) {
                return true;
            }
        }

        return false;
    }

    /** Texto comparável: sem acento, minúsculo e com espaços simples. */
    public static function normalize(?string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', Str::ascii((string) $value))));
    }

    /**
     * Motivo para não mover a task: inexistente ou invisível para a pessoa, já no destino ou sem permissão (mover na
     * origem e criar no destino, pela TaskPolicy).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function blocker(?Task $task, TaskBoard $to, User $actor): array
    {
        if ($task === null || ! Gate::forUser($actor)->allows('view', $task)) {
            return ['not_found', 'Task não encontrada.'];
        }
        if ($task->board === $to) {
            return ['same_board', "Já está em {$to->label()}."];
        }
        if (! Gate::forUser($actor)->allows('move', [$task, $to])) {
            return ['forbidden', "Sem permissão para mover de {$task->board->label()} para {$to->label()}."];
        }

        return [null, null];
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Task>
     */
    private function load(array $ids): Collection
    {
        return Task::query()->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * @param  Collection<int, Task>  $tasks
     * @return array<string, mixed>
     */
    private function fieldPreview(string $field, Collection $tasks, TaskBoard $to): array
    {
        $values = [];
        foreach ($tasks as $task) {
            $value = $task->{$field};
            if ($value === null || $value === '') {
                continue;
            }
            $value = (string) $value;
            $values[$value] ??= ['value' => $value, 'count' => 0, 'boards' => [], ...$this->resolve($field, $value, $task->board, $to)];
            $values[$value]['count']++;
            $values[$value]['boards'][$task->board->value] = $task->board->value;
        }

        return [
            'field' => $field,
            'label' => self::FIELD_LABELS[$field] ?? $field,
            'options' => $this->optionsFor($field, $to),
            'free' => $this->optionsFor($field, $to) === [],
            'values' => array_values(array_map(fn (array $row): array => [...$row, 'boards' => array_values($row['boards'])], $values)),
        ];
    }

    /**
     * Colunas personalizadas preenchidas: as com opções (status, etiquetas) entram na comparação como os campos fixos;
     * as sem coluna correspondente no destino (mesmo tipo e chave ou rótulo) entram nos avisos. As demais com
     * correspondente passam com o valor como está.
     *
     * @param  EloquentCollection<int, Task>  $tasks
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function customPreview(EloquentCollection $tasks, TaskBoard $to): array
    {
        $values = $this->custom->values($tasks);
        $fields = [];
        $unmatched = [];
        foreach ($tasks as $task) {
            foreach ($values[$task->id] ?? [] as ['column' => $column, 'value' => $value]) {
                $field = TaskCustomColumns::PREFIX.$column->key;
                $destination = $this->custom->destinationFor($column, $to);
                if ($destination === null) {
                    $unmatched[$field] ??= ['field' => $field, 'label' => $column->label, 'boards' => [$task->board->label()], 'count' => 0,
                        'message' => "Coluna personalizada sem correspondente em {$to->label()} (mesmo nome e tipo). O valor fica guardado na task, mas não aparece lá."];
                    $unmatched[$field]['count']++;

                    continue;
                }
                if (! $this->custom->hasOptions($destination)) {
                    continue;
                }
                $fields[$field] ??= ['field' => $field, 'label' => $column->label, 'options' => $destination->options, 'free' => $destination->options === [], 'values' => []];
                foreach ((array) $value as $label) {
                    if (! is_string($label) || $label === '') {
                        continue;
                    }
                    $fields[$field]['values'][$label] ??= ['value' => $label, 'count' => 0, 'boards' => [], ...$this->resolve($field, $label, $task->board, $to)];
                    $fields[$field]['values'][$label]['count']++;
                    $fields[$field]['values'][$label]['boards'][$task->board->value] = $task->board->value;
                }
            }
        }
        $fields = array_map(fn (array $entry): array => [...$entry, 'values' => array_values(array_map(fn (array $row): array => [...$row, 'boards' => array_values($row['boards'])], $entry['values']))], $fields);

        return [array_values($fields), array_values($unmatched)];
    }

    /**
     * Leva os valores personalizados da task para as colunas correspondentes do destino, com os rótulos mapeados.
     *
     * @param  array<string, array<string, ?string>>  $mapping
     */
    private function moveCustomValues(Task $task, TaskBoard $to, array $mapping, bool $keepUnmapped): void
    {
        foreach ($this->custom->values(new EloquentCollection([$task]))[$task->id] ?? [] as ['column' => $column, 'value' => $value]) {
            $destination = $this->custom->destinationFor($column, $to);
            if ($destination !== null && $this->custom->hasOptions($destination)) {
                $field = TaskCustomColumns::PREFIX.$column->key;
                $labels = [];
                foreach ((array) $value as $label) {
                    if (! is_string($label) || $label === '') {
                        continue;
                    }
                    $resolved = $this->resolve($field, $label, $task->board, $to, $mapping[$field] ?? []);
                    $target = $resolved['match'] === self::MISSING ? ($keepUnmapped ? $label : null) : $resolved['target'];
                    if ($target !== null && ! in_array($target, $labels, true)) {
                        $labels[] = $target;
                    }
                }
                $value = $this->custom->isList($destination) ? $labels : ($labels[0] ?? null);
            }
            $this->custom->transfer($task, $column, $destination, $value);
        }
    }

    /**
     * Campos preenchidos nas tasks que não são usados no quadro de destino.
     *
     * @param  EloquentCollection<int, Task>  $tasks
     * @return list<array{field: string, label: string, boards: list<string>, count: int, message: string}>
     */
    private function boardOnly(EloquentCollection $tasks, TaskBoard $to): array
    {
        $tasks->loadCount('sprints');
        $rows = [];
        foreach (self::BOARD_ONLY as $field => $definition) {
            if (in_array($to, $definition['boards'], true)) {
                continue;
            }
            $count = $tasks->filter(fn (Task $task): bool => match ($field) {
                'sprints' => (int) $task->sprints_count > 0,
                'requester' => filled($task->requester_name) || filled($task->requester_email),
                default => $task->{$field} !== null,
            })->count();
            if ($count === 0) {
                continue;
            }
            $boards = array_map(fn (TaskBoard $board): string => $board->label(), $definition['boards']);
            $rows[] = [
                'field' => $field,
                'label' => $definition['label'],
                'boards' => $boards,
                'count' => $count,
                'message' => 'Só é usado em '.implode(', ', $boards).". Fica guardado na task, mas {$to->label()} não mostra.",
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{label: string, color: ?string}>
     */
    private function optionsFor(string $field, TaskBoard $to): array
    {
        return $this->options["{$to->value}.{$field}"] ??= TaskFieldOption::labels($field, $to);
    }

    /**
     * @return array<string, array<string, ?string>>
     */
    private function savedFor(TaskBoard $from, TaskBoard $to): array
    {
        return $this->saved["{$from->value}>{$to->value}"] ??= BoardFieldMapping::forPair($from, $to);
    }

    /**
     * Opção do destino mais parecida com o valor (rótulos normalizados), ou a primeira quando nenhuma se parece.
     *
     * @param  list<string>  $labels
     */
    private function suggest(string $value, array $labels): ?string
    {
        $best = null;
        $bestScore = -1.0;
        $normalized = self::normalize($value);
        foreach ($labels as $label) {
            similar_text($normalized, self::normalize($label), $percent);
            $candidate = self::normalize($label);
            if ($candidate !== '' && (str_contains($candidate, $normalized) || str_contains($normalized, $candidate))) {
                $percent += 50;
            }
            if ($percent > $bestScore) {
                $best = $label;
                $bestScore = $percent;
            }
        }

        return $best;
    }
}
