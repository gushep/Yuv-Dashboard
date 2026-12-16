<?php

namespace App\Services;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\TaskCustomValue;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\TaskBoard;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Colunas das tasks num lugar só: as fixas da task (criadas sob demanda em board_columns, com rótulo, posição e ocultar
 * editáveis) e as personalizadas, com o valor de cada task em task_custom_values. Desde o quadro único (15/12/2026) as
 * duas valem para qualquer task e ficam guardadas em Tarefas (CUSTOM_BOARD); as fixas antigas do Funil e do Backlog
 * ficaram arquivadas (migration 2026_12_15_142000). Valida e grava os valores por tipo (com histórico `custom:<key>`), monta a lista de colunas das telas
 * e os filtros por coluna personalizada.
 *
 * @phpstan-type ScreenColumn array{id: int, key: string, customKey: ?string, field: ?string, label: string, type: string, options: list<array{label: string, color: ?string}>, system: bool, hidden: bool, position: int}
 */
class BoardColumns
{
    /**
     * Colunas fixas: chave nas telas (a mesma do JSON da task) => rótulo, tipo e campo do PATCH /api/tasks (nulo quando
     * não se edita por ali). Status, tipo, prioridade e planejada usam as opções do TaskFieldOption. O vínculo com a
     * demanda de origem (demand_id, "Conectar quadros" no Monday) não é coluna das telas: continua na task, na API e no
     * fluxo Aprovar/Planejar, e a linha antiga dele em board_columns fica de fora de columns().
     */
    public const SYSTEM = [
        'id' => ['Código', 'number', null],
        'name' => ['Nome', 'text', 'name'],
        'assignees' => ['Responsáveis', 'people', 'assignees'],
        'status' => ['Status', 'status', 'status'],
        'type' => ['Tipo', 'status', 'type'],
        'priority' => ['Prioridade', 'status', 'priority'],
        'planned' => ['Planejada', 'status', 'planned'],
        'estimateHours' => ['Tempo estimado', 'number', 'estimate_hours'],
        'realHours' => ['Tempo real', 'number', 'real_hours'],
        'rework' => ['Retrabalho', 'checkbox', 'rework'],
        'productionBug' => ['Bug produção', 'checkbox', 'production_bug'],
        'client' => ['Cliente', 'text', 'client'],
        'sprints' => ['Sprint', 'sprint', 'sprints'],
        'epic' => ['Épico', 'epic', 'epic_id'],
        'remainingHours' => ['Tempo restante revisado', 'number', 'remaining_hours'],
        'impediment' => ['Impedimento', 'text', 'impediment'],
        'module' => ['Módulo', 'text', 'module'],
        'startsOn' => ['Data início', 'date', 'starts_on'],
        'completedOn' => ['Data de conclusão', 'date', 'completed_on'],
        'newFeature' => ['Nova funcionalidade', 'checkbox', 'new_feature'],
        'description' => ['Descrição', 'long_text', 'description'],
        'requirements' => ['Requisitos', 'long_text', 'requirements'],
    ];

    /** Ordem padrão das colunas fixas na tabela principal (posição = índice + 1, ×10). */
    public const SYSTEM_ORDER = [
        'id', 'name', 'assignees', 'status', 'type', 'priority', 'planned', 'estimateHours', 'realHours',
        'rework', 'productionBug', 'client', 'sprints', 'epic', 'remainingHours', 'impediment', 'module',
        'startsOn', 'completedOn', 'newFeature', 'description', 'requirements',
    ];

    /** Campo do mapeamento do Monday (MondayItemMapper) => chave da coluna fixa. */
    public const MAPPED_FIELDS = [
        'name' => 'name', 'status' => 'status', 'type' => 'type', 'priority' => 'priority', 'planned' => 'planned',
        'estimate_hours' => 'estimateHours', 'real_hours' => 'realHours', 'remaining_hours' => 'remainingHours',
        'impediment' => 'impediment', 'module' => 'module', 'production_bug' => 'productionBug', 'rework' => 'rework',
        'new_feature' => 'newFeature', 'client' => 'client', 'description' => 'description', 'requirements' => 'requirements',
        'starts_on' => 'startsOn', 'completed_on' => 'completedOn', 'people' => 'assignees', 'sprint' => 'sprints',
        'epic' => 'epic',
    ];

    /** Quadro dono das colunas personalizadas, que valem para as tasks de todos os quadros. */
    public const CUSTOM_BOARD = TaskBoard::Tasks;

    /** Operadores do filtro por coluna personalizada (Task::scopeWhereCustom). */
    public const OPERATORS = ['eq', 'neq', 'contains', 'not_contains', 'empty', 'not_empty', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in'];

    private const MAX_TEXT = 2000;

    private const MAX_LONG_TEXT = 100000;

    /** @var array<string, string> rótulos das colunas personalizadas por chave, para o histórico */
    private array $historyLabels = [];

    /** @var array<string, array<string, list<array{label: string, color: ?string}>>> opções das colunas fixas por quadro e campo */
    private array $systemOptions = [];

    /**
     * Cria as colunas fixas que ainda não existem, depois das que já estão lá. Desde o quadro único (15/12/2026) há um
     * conjunto só, guardado em Tarefas (CUSTOM_BOARD); o quadro informado por chamadas antigas é ignorado.
     */
    public function ensureSystem(?TaskBoard $board = null): void
    {
        $existing = BoardColumn::query()->where('board', self::CUSTOM_BOARD->value)->where('is_system', true)->pluck('key')->all();
        $missing = array_diff(array_keys(self::SYSTEM), $existing);
        if ($missing === []) {
            return;
        }
        $order = array_flip(self::SYSTEM_ORDER);
        foreach ($missing as $key) {
            [$label, $type] = self::SYSTEM[$key];
            BoardColumn::query()->firstOrCreate(['board' => self::CUSTOM_BOARD->value, 'key' => $key], [
                'label' => $label, 'type' => $type, 'position' => ($order[$key] + 1) * 10, 'is_system' => true,
            ]);
        }
    }

    /**
     * Colunas na ordem das telas, iguais para todas as tasks: as fixas (só as que ainda estão em SYSTEM) e as
     * personalizadas (arquivadas só quando pedidas), todas guardadas em Tarefas. O quadro informado é ignorado.
     *
     * @return Collection<int, BoardColumn>
     */
    public function columns(?TaskBoard $board = null, bool $withArchived = false): Collection
    {
        $this->ensureSystem();

        return BoardColumn::query()
            ->where('board', self::CUSTOM_BOARD->value)
            ->where(fn (Builder $query) => $query->where('is_system', false)
                ->orWhere(fn (Builder $system) => $system->where('is_system', true)->whereIn('key', array_keys(self::SYSTEM))))
            ->when(! $withArchived, fn (Builder $query) => $query->whereNull('archived_at'))
            ->orderBy('position')->orderBy('id')->get();
    }

    /**
     * Colunas no formato das telas (BoardColumns do front, modal): {key, label, type, options, system, hidden,
     * position}; a chave das personalizadas é `custom:<key>` e o valor fica em `task.custom[key]`. O quadro informado
     * é ignorado (quadro único).
     *
     * @param  array<string, list<array{label: string, color: ?string}>>|null  $fieldOptions  opções já lidas (TaskFieldOption::labelsForFields)
     * @return list<ScreenColumn>
     */
    public function screenColumns(?TaskBoard $board = null, ?array $fieldOptions = null): array
    {
        if ($fieldOptions !== null) {
            $this->systemOptions[self::CUSTOM_BOARD->value] = $fieldOptions;
        } else {
            unset($this->systemOptions[self::CUSTOM_BOARD->value]);
        }

        return $this->columns()->map(fn (BoardColumn $column): array => $this->screen($column))->values()->all();
    }

    /**
     * @return ScreenColumn
     */
    public function screen(BoardColumn $column): array
    {
        $system = $column->is_system;
        $field = $system ? (self::SYSTEM[$column->key][2] ?? null) : null;

        return [
            'id' => $column->id,
            'key' => $column->screenKey(),
            'customKey' => $system ? null : $column->key,
            'field' => $field,
            'label' => $column->label,
            'type' => $column->type->value,
            'options' => $system ? $this->systemOptions($column) : $column->options(),
            'system' => $system,
            'hidden' => $column->hidden,
            'position' => $column->position,
        ];
    }

    /**
     * Coluna na tela de gestão (Configurações): o formato das telas, mais arquivamento, origem no Monday e quantas
     * tasks têm valor.
     *
     * @return array<string, mixed>
     */
    public function admin(BoardColumn $column): array
    {
        return [
            ...$this->screen($column),
            'board' => $column->board->value,
            'typeLabel' => $column->type->label(),
            'archivedAt' => $column->archived_at?->toIso8601String(),
            'mondayColumnId' => $column->monday_column_id,
            'valuesCount' => $column->is_system ? null : (int) ($column->values_count ?? $column->values()->count()),
        ];
    }

    /**
     * Colunas personalizadas ativas (globais, valem para as tasks de qualquer quadro), por chave.
     *
     * @return Collection<string, BoardColumn>
     */
    public function customColumns(): Collection
    {
        return BoardColumn::query()->onBoard(self::CUSTOM_BOARD)->where('is_system', false)->whereNull('archived_at')->get()->keyBy('key');
    }

    /**
     * Valores das colunas personalizadas ativas da task, por chave (o `custom` do JSON da task).
     *
     * @return array<string, mixed>
     */
    public function valuesOf(Task $task): array
    {
        $values = [];
        foreach ($task->customValues as $value) {
            $column = $value->column;
            if ($column !== null && ! $column->is_system && $column->archived_at === null && $column->board === self::CUSTOM_BOARD) {
                $values[$column->key] = $value->value;
            }
        }

        return $values;
    }

    /**
     * Erros dos valores personalizados informados para uma task, por campo (`custom.<key>`).
     *
     * @return array<string, string>
     */
    public function errors(mixed $custom): array
    {
        if ($custom === null) {
            return [];
        }
        if (! is_array($custom) || ($custom !== [] && array_is_list($custom))) {
            return ['custom' => 'Informe os campos personalizados como {chave: valor}.'];
        }
        $columns = $this->customColumns();
        $errors = [];
        foreach ($custom as $key => $value) {
            $key = $this->stripPrefix((string) $key);
            $column = $columns->get($key);
            if ($column === null) {
                $errors["custom.{$key}"] = "A coluna \"{$key}\" não existe.";

                continue;
            }
            [$error] = $this->check($column, $value);
            if ($error !== null) {
                $errors["custom.{$key}"] = $error;
            }
        }

        return $errors;
    }

    /**
     * Confere e normaliza um valor para o tipo da coluna. Vazio (nulo, texto em branco, lista vazia, caixa desmarcada)
     * vira nulo e apaga o valor.
     *
     * @return array{0: ?string, 1: mixed} mensagem de erro (ou nulo) e o valor normalizado
     */
    public function check(BoardColumn $column, mixed $value): array
    {
        $label = $column->label;
        if ($value === null || $value === [] || (is_string($value) && trim($value) === '')) {
            return [null, null];
        }
        $text = is_scalar($value) ? trim((string) $value) : null;

        return match ($column->type) {
            BoardColumnType::Text => $text !== null && mb_strlen($text) <= self::MAX_TEXT ? [null, $text] : ["{$label}: informe um texto de até ".self::MAX_TEXT.' caracteres.', null],
            BoardColumnType::LongText => is_string($value) && mb_strlen($value) <= self::MAX_LONG_TEXT ? [null, trim($value)] : ["{$label}: informe um texto de até 100.000 caracteres.", null],
            BoardColumnType::Number => is_numeric($value) && abs((float) $value) < 1e12 ? [null, $value + 0] : ["{$label}: informe um número.", null],
            BoardColumnType::Date => $text !== null && self::isDate($text) ? [null, $text] : ["{$label}: informe a data no formato AAAA-MM-DD.", null],
            BoardColumnType::Status => $text !== null && in_array($text, array_column($column->options(), 'label'), true) ? [null, $text] : ["{$label}: a opção \"{$text}\" não existe nesta coluna.", null],
            BoardColumnType::Tags => $this->checkTags($column, $value),
            BoardColumnType::People => $this->checkPeople($label, $value),
            BoardColumnType::Checkbox => $this->checkBoolean($label, $value),
            BoardColumnType::Link => $text !== null && mb_strlen($text) <= self::MAX_TEXT && preg_match('#^https?://#i', $text) && filter_var($text, FILTER_VALIDATE_URL) ? [null, $text] : ["{$label}: informe um link começando com http:// ou https://.", null],
            BoardColumnType::Email => $text !== null && mb_strlen($text) <= 255 && filter_var($text, FILTER_VALIDATE_EMAIL) ? [null, mb_strtolower($text)] : ["{$label}: informe um e-mail válido.", null],
            BoardColumnType::Phone => $text !== null && preg_match('/^\+?[0-9 ().\-]{3,40}$/', $text) ? [null, $text] : ["{$label}: informe um telefone com números, espaços, parênteses, + ou -.", null],
            BoardColumnType::Timeline => $this->checkTimeline($label, $value),
            default => ["{$label}: coluna sem edição por aqui.", null],
        };
    }

    /**
     * Grava os valores personalizados (já validados) da task. Cada valor que muda vai para o histórico como
     * `custom:<key>`, com o autor e a origem informados; sem `$record`, só grava (importação: o histórico vem do log).
     *
     * @param  array<string, mixed>  $custom
     * @return array<string, array{0: mixed, 1: mixed}> valores anterior e novo, no formato do histórico, por campo
     */
    public function apply(Task $task, array $custom, ?User $actor = null, string $source = 'metrics', bool $record = true, ?Carbon $at = null): array
    {
        $columns = $this->customColumns();
        $changes = [];
        foreach ($custom as $key => $raw) {
            $column = $columns->get($this->stripPrefix((string) $key));
            if ($column === null) {
                continue;
            }
            [$error, $value] = $this->check($column, $raw);
            if ($error !== null) {
                throw ValidationException::withMessages(["custom.{$column->key}" => $error]);
            }
            $change = $this->store($task, $column, $value);
            if ($change === null) {
                continue;
            }
            $changes[$column->historyField()] = $change;
            if ($record) {
                $task->recordEvent($column->historyField(), $change[0], $change[1], $actor, $source, $at);
            }
        }
        if ($changes !== []) {
            Task::query()->whereKey($task->getKey())->update(['updated_at' => now()]);
            $task->unsetRelation('customValues');
        }

        return $changes;
    }

    /**
     * Grava um valor já normalizado. Devolve os valores anterior e novo (formato do histórico) ou nulo se nada mudou.
     *
     * @return array{0: mixed, 1: mixed}|null
     */
    public function store(Task $task, BoardColumn $column, mixed $value): ?array
    {
        $existing = TaskCustomValue::query()->where('task_id', $task->getKey())->where('board_column_id', $column->getKey())->first();
        $before = $existing?->value;
        if ($this->same($before, $value)) {
            return null;
        }
        if ($value === null) {
            $existing?->delete();
        } else {
            TaskCustomValue::query()->updateOrCreate(
                ['task_id' => $task->getKey(), 'board_column_id' => $column->getKey()],
                ['value' => $value, ...$this->searchable($column->type, $value)],
            );
        }

        return [$this->historyValue($column->type, $before), $this->historyValue($column->type, $value)];
    }

    /** Copia os valores personalizados de uma task para outra (duplicar). */
    public function copyValues(Task $from, Task $to): void
    {
        TaskCustomValue::query()->where('task_id', $from->getKey())->get()->each(fn (TaskCustomValue $value) => TaskCustomValue::query()->updateOrCreate(
            ['task_id' => $to->getKey(), 'board_column_id' => $value->board_column_id],
            ['value' => $value->value, 'value_text' => $value->value_text, 'value_number' => $value->value_number],
        ));
    }

    /**
     * Rótulo do campo `custom:<key>` no histórico (o rótulo atual da coluna).
     */
    public function historyLabel(string $field): ?string
    {
        if (! str_starts_with($field, BoardColumn::CUSTOM_PREFIX)) {
            return null;
        }
        $key = $this->stripPrefix($field);

        return $this->historyLabels[$key] ??= (string) (BoardColumn::query()->where('key', $key)->where('is_system', false)
            ->orderByRaw('case when board = ? then 0 else 1 end', [self::CUSTOM_BOARD->value])->orderBy('id')->value('label') ?? $key);
    }

    /**
     * Filtra pelo valor de uma coluna personalizada global, em tasks de qualquer quadro. `<quadro>:<chave>` (visões
     * salvas antes das colunas globais) vale como `<chave>`, sem filtrar o quadro. Operadores: eq, neq,
     * contains, not_contains, empty, not_empty, gt, gte, lt, lte (número pelo valor; data e texto pela ordem do texto)
     * in/not_in (algum/nenhum da lista). Em etiquetas e pessoas, eq/neq/in conferem se a lista tem o item. Caixa de seleção:
     * eq true ou not_empty (marcada), empty (desmarcada).
     *
     * @param  Builder<Task>  $query
     */
    public function filter(Builder $query, string $key, string $operator, mixed $value = null): void
    {
        if (! in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException("Operador de filtro inválido: {$operator}.");
        }
        $key = $this->stripPrefix($key);
        $parts = explode(':', $key, 2);
        if (count($parts) === 2 && TaskBoard::tryFrom($parts[0]) !== null) {
            $key = $parts[1];
        }
        $columns = BoardColumn::query()->where('board', self::CUSTOM_BOARD->value)->where('key', $key)->where('is_system', false)->get(['id', 'type']);
        $ids = $columns->modelKeys();
        if ($operator === 'empty' || $operator === 'not_empty') {
            $method = $operator === 'empty' ? 'whereDoesntHave' : 'whereHas';
            $query->{$method}('customValues', fn (Builder $values) => $values->whereIn('board_column_id', $ids));

            return;
        }
        $negated = in_array($operator, ['neq', 'not_contains', 'not_in'], true);
        $positive = ['neq' => 'eq', 'not_contains' => 'contains', 'not_in' => 'in'][$operator] ?? $operator;
        $match = function (Builder $values) use ($columns, $positive, $value): void {
            $values->where(function (Builder $any) use ($columns, $positive, $value): void {
                foreach ($columns->groupBy(fn (BoardColumn $column): string => $column->type->value) as $type => $group) {
                    $any->orWhere(function (Builder $typed) use ($group, $type, $positive, $value): void {
                        $typed->whereIn('board_column_id', $group->modelKeys());
                        $this->condition($typed, BoardColumnType::from($type), $positive, $value);
                    });
                }
                if ($columns->isEmpty()) {
                    $any->whereRaw('1 = 0');
                }
            });
        };
        $negated ? $query->whereDoesntHave('customValues', $match) : $query->whereHas('customValues', $match);
    }

    /**
     * Cria uma coluna personalizada global no fim da lista (guardada em Tarefas). A chave sai do rótulo e não muda mais.
     *
     * @param  array{label: string, type: string, options?: list<array{label: string, color?: ?string}>|null, hidden?: bool}  $data
     */
    public function create(array $data): BoardColumn
    {
        $this->ensureSystem(self::CUSTOM_BOARD);
        $type = BoardColumnType::from($data['type']);

        return BoardColumn::query()->create([
            'board' => self::CUSTOM_BOARD->value,
            'key' => $this->uniqueKey($data['label']),
            'label' => $data['label'],
            'type' => $type,
            'settings' => $type->hasOptions() ? ['options' => $this->cleanOptions($data['options'] ?? [])] : null,
            'position' => (int) BoardColumn::query()->where('board', self::CUSTOM_BOARD->value)->max('position') + 10,
            'hidden' => (bool) ($data['hidden'] ?? false),
            'is_system' => false,
        ]);
    }

    /**
     * Duplica a coluna como uma personalizada global nova no fim da lista, com o mesmo tipo e as mesmas opções ("<nome>
     * (cópia)"). Com `$withValues`, copia também o valor de cada task (das fixas, o campo da própria task; valores que
     * não valem no tipo novo ficam vazios). Fixas sem campo editável simples (Código, Responsáveis, Sprint e Épico)
     * não se duplicam.
     *
     * @throws ValidationException
     */
    public function duplicate(BoardColumn $column, bool $withValues = false): BoardColumn
    {
        $field = $column->is_system ? (self::SYSTEM[$column->key][2] ?? null) : null;
        if ($column->type->isSystemOnly() || ($column->is_system && ($field === null || $column->key === 'assignees'))) {
            throw ValidationException::withMessages(['column' => "A coluna \"{$column->label}\" não pode ser duplicada."]);
        }

        return DB::transaction(function () use ($column, $field, $withValues): BoardColumn {
            $copy = $this->create([
                'label' => mb_substr("{$column->label} (cópia)", 0, 120),
                'type' => $column->type->value,
                'options' => $column->is_system ? $this->systemOptions($column) : $column->options(),
            ]);
            if (! $withValues) {
                return $copy;
            }
            if (! $column->is_system) {
                $column->values()->get()->each(fn (TaskCustomValue $value) => TaskCustomValue::query()->create([
                    'task_id' => $value->task_id, 'board_column_id' => $copy->id,
                    'value' => $value->value, 'value_text' => $value->value_text, 'value_number' => $value->value_number,
                ]));

                return $copy;
            }
            Task::withTrashed()->whereNotNull($field)->each(function (Task $task) use ($copy, $field): void {
                $raw = $task->getAttribute($field);
                [$error, $value] = $this->check($copy, $raw instanceof DateTimeInterface ? $raw->format('Y-m-d') : $raw);
                if ($error === null && $value !== null) {
                    $this->store($task, $copy, $value);
                }
            });

            return $copy;
        });
    }

    /**
     * Altera rótulo, ocultar, opções e tipo. Nas fixas só rótulo e ocultar. Trocar o tipo com valores preenchidos só
     * vale quando os valores se convertem (BoardColumnType::convertsTo); os valores são convertidos junto.
     *
     * @param  array{label?: string, type?: string, options?: list<array{label: string, color?: ?string}>|null, hidden?: bool}  $data
     *
     * @throws ValidationException
     */
    public function update(BoardColumn $column, array $data): BoardColumn
    {
        if ($column->is_system && (isset($data['type']) && $data['type'] !== $column->type->value || array_key_exists('options', $data))) {
            throw ValidationException::withMessages(['type' => 'Nas colunas fixas só o nome, a ordem e ocultar podem mudar. As opções de status, tipo, prioridade e planejada ficam em "Opções dos campos das tasks".']);
        }

        return DB::transaction(function () use ($column, $data): BoardColumn {
            $target = isset($data['type']) ? BoardColumnType::from($data['type']) : $column->type;
            if ($target !== $column->type) {
                $this->convert($column, $target);
            }
            $settings = $column->settings ?? [];
            if ($target->hasOptions()) {
                $settings['options'] = array_key_exists('options', $data) ? $this->cleanOptions($data['options'] ?? []) : ($settings['options'] ?? []);
                if ($target !== $column->type && $column->type === BoardColumnType::Status) {
                    $settings['options'] = $settings['options'] ?: $column->options();
                }
            } else {
                unset($settings['options']);
            }
            $column->fill([
                'label' => $data['label'] ?? $column->label,
                'hidden' => array_key_exists('hidden', $data) ? (bool) $data['hidden'] : $column->hidden,
                'type' => $target,
                'settings' => $settings === [] ? null : $settings,
            ])->save();

            return $column;
        });
    }

    /**
     * Nova ordem das colunas: a posição de cada uma é o seu índice na lista (as que ficaram de fora vão para o fim, na
     * ordem atual). O quadro informado é ignorado (quadro único).
     *
     * @param  list<int>  $ids
     */
    public function reorder(?TaskBoard $board, array $ids): void
    {
        $columns = $this->columns(withArchived: true);
        $order = [...array_values(array_intersect($ids, $columns->modelKeys())), ...array_values(array_diff($columns->modelKeys(), $ids))];
        DB::transaction(function () use ($order): void {
            foreach ($order as $index => $id) {
                BoardColumn::query()->whereKey($id)->update(['position' => ($index + 1) * 10]);
            }
        });
    }

    /**
     * Arquiva ou restaura uma coluna personalizada: os valores ficam guardados e voltam ao restaurar.
     *
     * @throws ValidationException
     */
    public function archive(BoardColumn $column, bool $archived): BoardColumn
    {
        if ($column->is_system) {
            throw ValidationException::withMessages(['archived' => 'Colunas fixas não podem ser arquivadas; use "ocultar".']);
        }
        $column->update(['archived_at' => $archived ? ($column->archived_at ?? now()) : null]);

        return $column;
    }

    /**
     * Chave nova e única entre as colunas globais, a partir do rótulo (sem acento, minúsculas, com _), sem repetir as
     * fixas.
     */
    public function uniqueKey(string $label): string
    {
        $base = Str::limit(Str::slug(Str::ascii($label), '_'), 60, '') ?: 'coluna';
        $taken = BoardColumn::query()->where('board', self::CUSTOM_BOARD->value)->pluck('key')->map(fn (string $key): string => mb_strtolower($key))->all();
        $reserved = array_map('mb_strtolower', array_keys(self::SYSTEM));
        $key = $base;
        for ($suffix = 2; in_array($key, $taken, true) || in_array($key, $reserved, true); $suffix++) {
            $key = "{$base}_{$suffix}";
        }

        return $key;
    }

    /**
     * Opções limpas: rótulo sem espaços sobrando, sem repetir, cor #RRGGBB ou nula.
     *
     * @param  array<int, mixed>  $options
     * @return list<array{label: string, color: ?string}>
     */
    public function cleanOptions(array $options): array
    {
        $clean = [];
        foreach ($options as $option) {
            $label = is_array($option) ? trim((string) ($option['label'] ?? '')) : trim((string) $option);
            $color = is_array($option) && is_string($option['color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $option['color']) ? $option['color'] : null;
            if ($label !== '' && ! in_array($label, array_column($clean, 'label'), true)) {
                $clean[] = ['label' => mb_substr($label, 0, 80), 'color' => $color];
            }
        }

        return $clean;
    }

    /**
     * Valor no formato do histórico: o próprio valor normalizado; caixa vazia é "não".
     */
    public function historyValue(BoardColumnType $type, mixed $value): mixed
    {
        if ($type === BoardColumnType::Checkbox) {
            return (bool) $value;
        }

        return $value;
    }

    /**
     * Texto e número pesquisáveis do valor: listas viram "|a|b|", caixa "1", período "de|até".
     *
     * @return array{value_text: ?string, value_number: ?float}
     */
    public function searchable(BoardColumnType $type, mixed $value): array
    {
        return match (true) {
            $value === null => ['value_text' => null, 'value_number' => null],
            $type->isList() => ['value_text' => '|'.implode('|', array_map('strval', (array) $value)).'|', 'value_number' => null],
            $type === BoardColumnType::Checkbox => ['value_text' => '1', 'value_number' => null],
            $type === BoardColumnType::Timeline => ['value_text' => ($value['from'] ?? '').'|'.($value['to'] ?? ''), 'value_number' => null],
            $type === BoardColumnType::Number => ['value_text' => (string) $value, 'value_number' => (float) $value],
            default => ['value_text' => is_scalar($value) ? (string) $value : json_encode($value), 'value_number' => null],
        };
    }

    /** Rótulo comparável: sem acento, minúsculas e espaços simples (acha a mesma coluna com outra grafia). */
    public static function normalizeLabel(string $label): string
    {
        return Str::squish(mb_strtolower(Str::ascii($label)));
    }

    public function stripPrefix(string $key): string
    {
        return str_starts_with($key, BoardColumn::CUSTOM_PREFIX) ? substr($key, strlen(BoardColumn::CUSTOM_PREFIX)) : $key;
    }

    /**
     * @param  Builder<TaskCustomValue>  $query
     */
    private function condition(Builder $query, BoardColumnType $type, string $operator, mixed $value): void
    {
        $like = fn (string $text): string => '%'.addcslashes($text, '%_\\').'%';
        if ($operator === 'in') {
            $query->where(function (Builder $any) use ($type, $value): void {
                foreach ((array) $value as $each) {
                    $any->orWhere(fn (Builder $one) => $this->condition($one, $type, 'eq', $each));
                }
                if ((array) $value === []) {
                    $any->whereRaw('1 = 0');
                }
            });

            return;
        }
        if ($operator === 'contains') {
            $query->where('value_text', 'like', $like((string) (is_scalar($value) ? $value : '')));

            return;
        }
        if ($type === BoardColumnType::Number && is_numeric($value)) {
            $query->where('value_number', ['eq' => '=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$operator], (float) $value);

            return;
        }
        if ($operator === 'eq') {
            match (true) {
                $type->isList() => $query->where('value_text', 'like', $like('|'.$value.'|')),
                $type === BoardColumnType::Checkbox => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? $query->where('value_text', '1') : $query->whereRaw('1 = 0'),
                default => $query->where('value_text', (string) (is_scalar($value) ? $value : '')),
            };

            return;
        }
        $query->where('value_text', ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$operator], (string) (is_scalar($value) ? $value : ''));
    }

    /**
     * Converte os valores já gravados para o novo tipo, ou recusa a troca quando não dá para converter.
     *
     * @throws ValidationException
     */
    private function convert(BoardColumn $column, BoardColumnType $target): void
    {
        if ($target->isSystemOnly()) {
            throw ValidationException::withMessages(['type' => 'Tipo inválido para coluna personalizada.']);
        }
        $values = $column->values()->get();
        if ($values->isEmpty()) {
            return;
        }
        if (! $column->type->convertsTo($target)) {
            throw ValidationException::withMessages(['type' => "Não dá para mudar de \"{$column->type->label()}\" para \"{$target->label()}\" com {$values->count()} task(s) preenchida(s). Arquive a coluna e crie outra, ou esvazie os valores antes."]);
        }
        foreach ($values as $value) {
            $converted = $target === BoardColumnType::Tags ? [(string) $value->value] : (is_scalar($value->value) ? (string) $value->value : json_encode($value->value));
            $value->update(['value' => $converted, ...$this->searchable($target, $converted)]);
        }
    }

    /**
     * Opções das colunas fixas com opções (status, tipo, prioridade, planejada), pelo cadastro do TaskFieldOption.
     *
     * @return list<array{label: string, color: ?string}>
     */
    private function systemOptions(BoardColumn $column): array
    {
        $field = self::SYSTEM[$column->key][2] ?? null;
        if (! in_array($field, TaskFieldOption::FIELDS, true)) {
            return [];
        }
        $this->systemOptions[$column->board->value] ??= TaskFieldOption::labelsForFields(TaskFieldOption::FIELDS, $column->board);

        return $this->systemOptions[$column->board->value][$field] ?? [];
    }

    /**
     * @return array{0: ?string, 1: mixed}
     */
    private function checkTags(BoardColumn $column, mixed $value): array
    {
        $labels = array_column($column->options(), 'label');
        $chosen = is_array($value) ? array_values(array_unique(array_map(fn (mixed $label): string => is_scalar($label) ? trim((string) $label) : '', $value))) : null;
        if ($chosen === null || count($chosen) > 100) {
            return ["{$column->label}: informe a lista de etiquetas.", null];
        }
        $unknown = array_diff($chosen, $labels);
        if ($unknown !== []) {
            return ["{$column->label}: a etiqueta \"".reset($unknown).'" não existe nesta coluna.', null];
        }

        return [null, $chosen === [] ? null : array_values(array_intersect($labels, $chosen))];
    }

    /**
     * @return array{0: ?string, 1: mixed}
     */
    private function checkPeople(string $label, mixed $value): array
    {
        $ids = is_array($value) ? array_values(array_unique(array_map(fn (mixed $id): int => filter_var($id, FILTER_VALIDATE_INT) === false ? 0 : (int) $id, $value))) : null;
        if ($ids === null || in_array(0, $ids, true) || count($ids) > 200) {
            return ["{$label}: informe a lista de pessoas.", null];
        }
        if (User::query()->whereKey($ids)->count() !== count($ids)) {
            return ["{$label}: pessoa não encontrada.", null];
        }
        sort($ids);

        return [null, $ids === [] ? null : $ids];
    }

    /**
     * @return array{0: ?string, 1: mixed}
     */
    private function checkBoolean(string $label, mixed $value): array
    {
        $checked = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $checked === null ? ["{$label}: informe sim ou não.", null] : [null, $checked ?: null];
    }

    /**
     * @return array{0: ?string, 1: mixed}
     */
    private function checkTimeline(string $label, mixed $value): array
    {
        $from = is_array($value) && is_string($value['from'] ?? null) ? $value['from'] : null;
        $to = is_array($value) && is_string($value['to'] ?? null) ? $value['to'] : null;
        if ($from === null || $to === null || ! self::isDate($from) || ! self::isDate($to)) {
            return ["{$label}: informe o início e o fim no formato AAAA-MM-DD.", null];
        }
        if ($to < $from) {
            return ["{$label}: o fim do período não pode ser antes do início.", null];
        }

        return [null, ['from' => $from, 'to' => $to]];
    }

    private function same(mixed $before, mixed $after): bool
    {
        return json_encode($before) === json_encode($after);
    }

    private static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
