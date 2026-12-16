<?php

namespace App\Services\MondayImport;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Services\BoardColumns;
use App\TaskBoard;

/**
 * Colunas dos quadros do Monday no Metrics (etapa `columns` da importação): as que o mapeador usa ligam as colunas
 * fixas da task (rótulo e posição do Monday na primeira vez); as demais viram colunas personalizadas (board_columns),
 * com as opções e cores de status e listas suspensas. Também converte os valores dos cards e do log de atividades no
 * formato das colunas personalizadas. Só lê o Monday.
 */
class MondayColumnSync
{
    /** Tipo da coluna no Monday => tipo da coluna personalizada. Espelhos viram texto (o valor de hoje). */
    public const TYPES = [
        'text' => 'text', 'long_text' => 'long_text', 'numbers' => 'number', 'date' => 'date', 'status' => 'status',
        'dropdown' => 'tags', 'tags' => 'tags', 'people' => 'people', 'checkbox' => 'checkbox', 'link' => 'link',
        'email' => 'email', 'phone' => 'phone', 'timeline' => 'timeline', 'mirror' => 'text', 'lookup' => 'text',
        'rating' => 'number', 'location' => 'text', 'country' => 'text', 'hour' => 'text', 'week' => 'text',
        'color_picker' => 'text', 'world_clock' => 'text',
    ];

    /** Tipos do Monday que não viram coluna, com o motivo. */
    public const SKIPPED = [
        'file' => 'os arquivos já são importados como anexos da task',
        'subtasks' => 'subelementos não existem no Metrics (use o checklist)',
        'direct_doc' => 'documento do Monday',
        'doc' => 'documento do Monday',
        'item_id' => 'é o id do card no Monday, guardado na própria task',
        'pulse_id' => 'é o id do card no Monday, guardado na própria task',
        'last_updated' => 'a atualização da task é registrada pelo Metrics',
        'creation_log' => 'a criação fica no histórico da task',
        'board_relation' => 'liga um quadro que não é sprint, épico nem demanda',
        'dependency' => 'dependência entre cards do Monday',
        'formula' => 'fórmula calculada pelo Monday',
        'button' => 'botão de automação do Monday',
        'auto_number' => 'numeração automática do Monday',
        'time_tracking' => 'controle de tempo do Monday',
        'vote' => 'votação do Monday',
        'progress' => 'progresso calculado pelo Monday',
    ];

    public function __construct(private BoardColumns $columns) {}

    /**
     * Sincroniza as colunas de um quadro. Fixas: liga a coluna do Monday e, na primeira vez, usa o título e a posição de
     * lá; coluna que o mapeador usa sem coluna fixa nas telas (a demanda de origem) não vira coluna. Personalizadas são globais (guardadas em Tarefas, BoardColumns::CUSTOM_BOARD): reaproveita a coluna ligada à
     * do Monday ou, senão, a de mesmo tipo e mesmo rótulo; cria as que faltam e acrescenta as opções novas do Monday;
     * nome, tipo, ordem e opções editados no Metrics ficam. Devolve as colunas personalizadas ativas por id da coluna
     * do Monday.
     *
     * @param  list<array<string, mixed>>  $mondayColumns
     * @return array<string, BoardColumn>
     */
    public function sync(TaskBoard $board, array $mondayColumns, MondayItemMapper $mapper, ImportReport $report, bool $quiet = false): array
    {
        $this->columns->ensureSystem($board);
        $system = BoardColumn::query()->where('board', $board->value)->where('is_system', true)->get()->keyBy('key');
        $global = BoardColumn::query()->where('board', BoardColumns::CUSTOM_BOARD->value)->where('is_system', false)->orderBy('position')->orderBy('id')->get();
        $byMonday = $global->whereNotNull('monday_column_id')->keyBy('monday_column_id');
        $mapped = $mapper->mappedColumns();
        $custom = [];
        foreach (array_values($mondayColumns) as $index => $mondayColumn) {
            $id = (string) $mondayColumn['id'];
            $title = mb_substr(trim((string) ($mondayColumn['title'] ?? '')) ?: $id, 0, 120);
            $mondayType = (string) ($mondayColumn['type'] ?? '');
            $position = ($index + 1) * 10;
            $systemKey = isset($mapped[$id]) ? (BoardColumns::MAPPED_FIELDS[$mapped[$id]] ?? null) : null;
            if (isset($mapped[$id])) {
                $column = $systemKey !== null ? $system->get($systemKey) : null;
                if ($column !== null && $column->monday_column_id === null) {
                    $column->update(['monday_column_id' => $id, 'label' => $title, 'position' => $position]);
                    $report->add('columns', 'updated');
                } else {
                    $report->add('columns', 'skipped');
                }

                continue;
            }
            $type = self::TYPES[$mondayType] ?? null;
            if ($type === null) {
                $reason = self::SKIPPED[$mondayType] ?? "tipo \"{$mondayType}\" sem equivalente no Metrics";
                $report->add('columns', 'skipped', $quiet ? null : "Coluna \"{$title}\" ({$mondayType}) do quadro {$board->label()} não vira coluna: {$reason}.");

                continue;
            }
            $options = BoardColumnType::from($type)->hasOptions() ? $this->options($mondayColumn) : null;
            $column = $byMonday->get($id) ?? $global->first(fn (BoardColumn $candidate): bool => $candidate->archived_at === null
                && $candidate->type->value === $type && BoardColumns::normalizeLabel($candidate->label) === BoardColumns::normalizeLabel($title));
            if ($column === null) {
                $column = BoardColumn::query()->create([
                    'board' => BoardColumns::CUSTOM_BOARD->value, 'key' => $this->columns->uniqueKey($title), 'label' => $title, 'type' => $type,
                    'settings' => array_filter(['options' => $options, 'monday_type' => $mondayType], fn (mixed $value): bool => $value !== null),
                    'position' => $board === BoardColumns::CUSTOM_BOARD ? $position : (int) BoardColumn::query()->where('board', BoardColumns::CUSTOM_BOARD->value)->max('position') + 10, 'monday_column_id' => $id,
                ]);
                $global->push($column);
                $byMonday->put($id, $column);
                $report->add('columns', 'created');
            } elseif (! $column->is_system && $options !== null && $column->type->hasOptions()) {
                $known = array_column($column->options(), 'label');
                $added = array_values(array_filter($options, fn (array $option): bool => ! in_array($option['label'], $known, true)));
                if ($added !== []) {
                    $column->update(['settings' => [...($column->settings ?? []), 'options' => [...$column->options(), ...$added]]]);
                    $report->add('columns', 'updated');
                } else {
                    $report->add('columns', 'skipped');
                }
            } else {
                $report->add('columns', 'skipped');
            }
            if (! $column->is_system && $column->archived_at === null) {
                $custom[$id] = $column;
            }
        }

        return $custom;
    }

    /**
     * Valor de uma coluna do card (column_values do Monday) no formato da coluna personalizada, já conferido pelo
     * tipo. Nulo quando vazio ou inválido.
     *
     * @param  array<string, mixed>  $columnValue  {id, type, text, value}
     */
    public function itemValue(BoardColumn $column, array $columnValue, MondayPeopleDirectory $people): mixed
    {
        $raw = json_decode((string) ($columnValue['value'] ?? ''), true);
        $text = trim((string) ($columnValue['text'] ?? ''));
        $value = match ($column->type) {
            BoardColumnType::Tags => $this->chosenLabels($column, $raw, $text),
            BoardColumnType::People => $this->people($raw, $people),
            BoardColumnType::Checkbox => is_array($raw) && filter_var($raw['checked'] ?? false, FILTER_VALIDATE_BOOLEAN),
            BoardColumnType::Date => is_array($raw) ? ($raw['date'] ?? null) : null,
            BoardColumnType::Timeline => is_array($raw) && isset($raw['from'], $raw['to']) ? ['from' => substr((string) $raw['from'], 0, 10), 'to' => substr((string) $raw['to'], 0, 10)] : null,
            BoardColumnType::Link => is_array($raw) ? ($raw['url'] ?? null) : ($text !== '' ? $text : null),
            BoardColumnType::Email => is_array($raw) ? ($raw['email'] ?? null) : ($text !== '' ? $text : null),
            BoardColumnType::Phone => is_array($raw) ? ($raw['phone'] ?? null) : ($text !== '' ? $text : null),
            BoardColumnType::Number => is_numeric($text) ? $text : null,
            default => $text !== '' ? $text : null,
        };

        return $this->columns->check($column, $value)[1];
    }

    /**
     * Valor do log de atividades (previous_value/value) no formato do histórico da coluna personalizada. Não confere
     * as opções atuais: o histórico guarda o rótulo que existia na época.
     *
     * @param  array<string, string>  $labels  rótulos de status por índice (mudanças em lote trazem só o índice)
     */
    public function logValue(BoardColumn $column, mixed $raw, array $labels, MondayPeopleDirectory $people): mixed
    {
        $array = is_array($raw) ? $raw : [];
        $scalar = function (array $keys) use ($raw, $array): ?string {
            if (is_scalar($raw)) {
                return trim((string) $raw) ?: null;
            }
            foreach ($keys as $key) {
                if (isset($array[$key]) && is_scalar($array[$key]) && trim((string) $array[$key]) !== '') {
                    return trim((string) $array[$key]);
                }
            }

            return null;
        };
        $value = match ($column->type) {
            BoardColumnType::Status => is_string($array['label']['text'] ?? null) ? trim($array['label']['text']) : ($labels[(string) ($array['label']['index'] ?? $array['index'] ?? '')] ?? null),
            BoardColumnType::Tags => $this->chosenNames($array['chosenValues'] ?? []),
            BoardColumnType::People => $this->people($array, $people),
            BoardColumnType::Checkbox => filter_var($array['checked'] ?? false, FILTER_VALIDATE_BOOLEAN),
            BoardColumnType::Date => is_string($array['date'] ?? null) ? substr($array['date'], 0, 10) : null,
            BoardColumnType::Timeline => isset($array['from'], $array['to']) ? ['from' => substr((string) $array['from'], 0, 10), 'to' => substr((string) $array['to'], 0, 10)] : null,
            BoardColumnType::Number => is_numeric($scalar(['value', 'text'])) ? $scalar(['value', 'text']) + 0 : null,
            BoardColumnType::Link => $scalar(['url', 'text']),
            BoardColumnType::Email => $scalar(['email', 'text']),
            BoardColumnType::Phone => $scalar(['phone', 'text']),
            default => $scalar(['text', 'value']),
        };

        return $this->columns->historyValue($column->type, $value);
    }

    /**
     * Opções de uma coluna de status ou lista suspensa, com as cores do Monday quando houver.
     *
     * @param  array<string, mixed>  $mondayColumn
     * @return list<array{label: string, color: ?string}>
     */
    public function options(array $mondayColumn): array
    {
        $settings = json_decode((string) ($mondayColumn['settings_str'] ?? ''), true) ?: [];
        $colors = is_array($settings['labels_colors'] ?? null) ? $settings['labels_colors'] : [];
        $options = [];
        foreach (is_array($settings['labels'] ?? null) ? $settings['labels'] : [] as $index => $label) {
            $name = is_array($label) ? ($label['name'] ?? $label['label'] ?? null) : $label;
            $id = is_array($label) ? (string) ($label['id'] ?? $index) : (string) $index;
            $color = is_array($label) && is_string($label['color'] ?? null) ? $label['color'] : ($colors[$id]['color'] ?? null);
            if (is_string($name) && trim($name) !== '') {
                $options[] = ['label' => trim($name), 'color' => is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : null];
            }
        }

        return $this->columns->cleanOptions($options);
    }

    /**
     * @return list<string>|null
     */
    private function chosenLabels(BoardColumn $column, mixed $raw, string $text): ?array
    {
        if ($text === '') {
            return null;
        }
        $labels = array_column($column->options(), 'label');
        $chosen = array_values(array_filter(array_map('trim', explode(',', $text)), fn (string $label): bool => $label !== ''));

        return array_values(array_intersect($chosen, $labels)) ?: (in_array($text, $labels, true) ? [$text] : null);
    }

    /**
     * Rótulos escolhidos numa mudança de lista suspensa do log ({chosenValues: [{id, name}]}).
     *
     * @return list<string>|null
     */
    private function chosenNames(mixed $choices): ?array
    {
        $names = [];
        foreach (is_array($choices) ? $choices : [] as $choice) {
            $name = is_array($choice) ? trim((string) ($choice['name'] ?? '')) : '';
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names === [] ? null : $names;
    }

    /**
     * Ids do Metrics das pessoas da coluna (quem não tem conta no Metrics fica de fora).
     *
     * @return list<int>|null
     */
    private function people(mixed $raw, MondayPeopleDirectory $people): ?array
    {
        $persons = is_array($raw) && is_array($raw['personsAndTeams'] ?? null) ? $raw['personsAndTeams'] : [];
        $ids = [];
        foreach ($persons as $person) {
            if (is_array($person) && ($person['kind'] ?? 'person') === 'person' && isset($person['id'])) {
                $ids[] = $people->userId((string) $person['id']);
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);

        return $ids === [] ? null : $ids;
    }
}
