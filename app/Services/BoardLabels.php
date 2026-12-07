<?php

namespace App\Services;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\TaskCustomValue;
use App\Models\TaskFieldOption;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Etiquetas (opções com cor) de uma coluna de status ou etiquetas, editadas na própria célula da tabela: renomear,
 * trocar a cor, acrescentar, reordenar e desativar, gravando tudo de uma vez ("Aplicar").
 *
 * - Colunas fixas (status, tipo, prioridade, planejada): as opções do quadro no TaskFieldOption. Se o quadro ainda usa as
 *   opções gerais, passa a ter as suas (as gerais continuam valendo para os outros quadros). Etiqueta retirada é
 *   arquivada (soft), e uma etiqueta com o nome de uma arquivada a reativa.
 * - Colunas personalizadas: a lista em settings.options; a retirada sai da lista, mas os valores gravados ficam.
 *
 * Renomear (`from` = rótulo anterior) troca também o valor já gravado nas tasks do quadro, inclusive arquivadas e na
 * lixeira. Essa troca é uma correção do cadastro, não uma mudança da task: é feita em massa, sem evento no histórico
 * (o histórico antigo continua com o rótulo da época), sem automações e sem espelho no Monday.
 */
class BoardLabels
{
    public function __construct(private BoardColumns $columns) {}

    /**
     * Grava a nova lista de etiquetas da coluna, na ordem informada, e devolve as etiquetas ativas.
     *
     * @param  list<array{label: string, color?: ?string, from?: ?string}>  $options
     * @return list<array{label: string, color: ?string}>
     *
     * @throws ValidationException
     */
    public function apply(BoardColumn $column, array $options): array
    {
        $field = $column->is_system ? (BoardColumns::SYSTEM[$column->key][2] ?? null) : null;
        if ($column->is_system ? ! in_array($field, TaskFieldOption::FIELDS, true) : ! $column->type->hasOptions()) {
            throw ValidationException::withMessages(['options' => 'Esta coluna não tem etiquetas.']);
        }
        $options = $this->clean($options);
        if ($options === []) {
            throw ValidationException::withMessages(['options' => 'Mantenha pelo menos uma etiqueta.']);
        }

        return DB::transaction(fn (): array => $column->is_system ? $this->applySystem($column, $field, $options) : $this->applyCustom($column, $options));
    }

    /**
     * @param  list<array{label: string, color: ?string, from: ?string}>  $options
     * @return list<array{label: string, color: ?string}>
     */
    private function applySystem(BoardColumn $column, string $field, array $options): array
    {
        $board = $column->board;
        $own = TaskFieldOption::query()->where('field', $field)->where('board', $board->value)->get();
        $byLabel = $own->keyBy('label');
        $claimed = [];
        $rows = [];
        // Primeiro o rótulo novo (reativa a arquivada de mesmo nome), depois o rótulo anterior, senão uma nova.
        foreach ($options as $index => $option) {
            $row = $byLabel->get($option['label']);
            if ($row !== null) {
                $rows[$index] = $row;
                $claimed[$row->id] = true;
            }
        }
        foreach ($options as $index => $option) {
            $row = $option['from'] !== null ? $byLabel->get($option['from']) : null;
            if (! isset($rows[$index]) && $row !== null && ! isset($claimed[$row->id])) {
                $rows[$index] = $row;
                $claimed[$row->id] = true;
            }
        }
        foreach ($own as $row) {
            if (! isset($claimed[$row->id]) && $row->archived_at === null) {
                $row->update(['archived_at' => now()]);
            }
        }
        // Rótulos temporários evitam colidir com o índice único enquanto as etiquetas trocam de nome entre si.
        foreach ($rows as $index => $row) {
            if ($row->label !== $options[$index]['label']) {
                $row->update(['label' => "\u{1}{$row->id}"]);
            }
        }
        foreach ($options as $index => $option) {
            $values = ['label' => $option['label'], 'color' => $option['color'], 'position' => $index, 'archived_at' => null];
            isset($rows[$index]) ? $rows[$index]->update($values) : TaskFieldOption::query()->create(['field' => $field, 'board' => $board->value, ...$values]);
        }
        $renames = $this->renames($options);
        if ($renames !== []) {
            $tasks = fn () => Task::withTrashed()->where('board', $board->value);
            foreach (array_keys($renames) as $index => $from) {
                $tasks()->where($field, $from)->update([$field => "\u{1}{$index}"]);
            }
            foreach (array_values($renames) as $index => $to) {
                $tasks()->where($field, "\u{1}{$index}")->update([$field => $to]);
            }
        }

        return TaskFieldOption::labels($field, $board);
    }

    /**
     * @param  list<array{label: string, color: ?string, from: ?string}>  $options
     * @return list<array{label: string, color: ?string}>
     */
    private function applyCustom(BoardColumn $column, array $options): array
    {
        $clean = array_map(fn (array $option): array => ['label' => $option['label'], 'color' => $option['color']], $options);
        $column->update(['settings' => [...($column->settings ?? []), 'options' => $clean]]);
        $renames = $this->renames($options);
        if ($renames !== []) {
            $column->values()->get()->each(function (TaskCustomValue $value) use ($column, $renames): void {
                $renamed = $column->type === BoardColumnType::Tags
                    ? array_values(array_unique(array_map(fn (mixed $label): mixed => $renames[$label] ?? $label, (array) $value->value)))
                    : ($renames[$value->value] ?? $value->value);
                if ($renamed !== $value->value) {
                    $value->update(['value' => $renamed, ...$this->columns->searchable($column->type, $renamed)]);
                }
            });
        }

        return $column->refresh()->options();
    }

    /**
     * Rótulos anteriores => novos, só dos que mudaram de nome.
     *
     * @param  list<array{label: string, color: ?string, from: ?string}>  $options
     * @return array<string, string>
     */
    private function renames(array $options): array
    {
        $renames = [];
        foreach ($options as $option) {
            if ($option['from'] !== null && $option['from'] !== $option['label']) {
                $renames[$option['from']] = $option['label'];
            }
        }

        return $renames;
    }

    /**
     * Etiquetas sem espaços sobrando e sem repetir (rótulo nem rótulo anterior).
     *
     * @param  list<array{label: string, color?: ?string, from?: ?string}>  $options
     * @return list<array{label: string, color: ?string, from: ?string}>
     */
    private function clean(array $options): array
    {
        $clean = [];
        $froms = [];
        foreach ($options as $option) {
            $label = mb_substr(trim((string) ($option['label'] ?? '')), 0, 80);
            $from = trim((string) ($option['from'] ?? ''));
            if ($label === '' || in_array($label, array_column($clean, 'label'), true)) {
                continue;
            }
            $from = $from === '' || in_array($from, $froms, true) ? null : $from;
            if ($from !== null) {
                $froms[] = $from;
            }
            $clean[] = ['label' => $label, 'color' => $option['color'] ?? null, 'from' => $from];
        }

        return $clean;
    }
}
