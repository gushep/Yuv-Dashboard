<?php

namespace App\Services\MondayImport;

use App\Services\MondayService;

/**
 * Converte um valor do log de atividades do Monday no formato que o TaskObserver grava no histórico das tasks: texto
 * para status, tipo, prioridade, planejada e cliente; número para as horas; sim/não para as caixas; AAAA-MM-DD para as
 * datas; ids do Metrics para épico e demanda; listas ordenadas de ids do Metrics para responsáveis e sprints (pessoas
 * sem conta no Metrics e cards não importados ficam de fora).
 */
class MondayFieldHistory
{
    /** @var array<string, array<string, string>> rótulos de status por id da coluna */
    private array $labels = [];

    /**
     * @param  list<array<string, mixed>>  $columns  colunas do quadro no Monday
     * @param  array<string, int>  $sprints  id da sprint por id do card no Monday
     * @param  array<string, int>  $epics  id do épico por id do card no Monday
     * @param  array<string, array{id: int, rank: int}>  $tasks  task e posição do quadro no fluxo, por id do card no Monday
     * @param  int  $rank  posição no fluxo do quadro das tasks convertidas (a demanda vem de um quadro anterior)
     */
    public function __construct(
        private MondayService $monday,
        private MondayItemMapper $mapper,
        private array $columns,
        private MondayPeopleDirectory $people,
        private array $sprints,
        private array $epics,
        private array $tasks,
        private int $rank,
    ) {}

    public function value(string $field, ?string $columnId, mixed $raw): mixed
    {
        return match ($field) {
            'name' => MondayItemMapper::limit('name', $this->scalar($raw, ['name', 'value', 'text'])),
            'status', 'type', 'priority', 'planned', 'client', 'impediment', 'module' => MondayItemMapper::limit($field, $this->text($raw, $columnId)),
            'estimate_hours', 'real_hours', 'remaining_hours' => $this->hours($raw, $columnId),
            'production_bug', 'rework', 'new_feature' => is_array($raw) && filter_var($raw['checked'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'starts_on', 'completed_on' => $this->date($raw),
            'assignees' => $this->sorted(array_map(fn (string $id): ?int => $this->people->userId($id), $this->personIds($raw))),
            'sprints' => $this->sorted(array_map(fn (string $id): ?int => $this->sprints[$id] ?? null, $this->linkedIds($raw))),
            'epic_id' => collect($this->linkedIds($raw))->map(fn (string $id): ?int => $this->epics[$id] ?? null)->filter()->first(),
            'demand_id' => collect($this->linkedIds($raw))->map(fn (string $id): ?array => $this->tasks[$id] ?? null)
                ->filter(fn (?array $task): bool => $task !== null && $task['rank'] < $this->rank)->sortByDesc('rank')->first()['id'] ?? null,
            default => null,
        };
    }

    /**
     * Texto de colunas de status, lista suspensa ou texto. Mudanças em lote trazem só o índice do rótulo.
     */
    private function text(mixed $raw, ?string $columnId): string
    {
        if (! is_array($raw)) {
            return is_scalar($raw) ? trim((string) $raw) : '';
        }
        if (isset($raw['label']) || isset($raw['index'])) {
            $text = $raw['label']['text'] ?? $this->labels($columnId)[(string) ($raw['label']['index'] ?? $raw['index'] ?? '')] ?? '';

            return is_string($text) ? trim($text) : '';
        }
        if (isset($raw['chosenValues']) && is_array($raw['chosenValues'])) {
            return implode(', ', array_filter(array_map(fn (mixed $choice): string => is_array($choice) ? trim((string) ($choice['name'] ?? '')) : '', $raw['chosenValues'])));
        }

        return $this->scalar($raw, ['text', 'value']);
    }

    private function hours(mixed $raw, ?string $columnId): ?float
    {
        $text = is_array($raw) ? $this->scalar($raw, ['value', 'text']) : (is_scalar($raw) ? trim((string) $raw) : '');
        $value = ['id' => (string) $columnId, 'type' => $this->mapper->columnType($columnId), 'text' => $text];
        if (is_array($raw) && isset($raw['duration'])) {
            $value['duration'] = $raw['duration'];
        }
        $hours = $this->monday->hours(['column_values' => [$value]], (string) $columnId);

        return $hours !== null && $hours >= 0 && $hours < 1_000_000 ? (float) round($hours, 2) : null;
    }

    private function date(mixed $raw): ?string
    {
        $date = is_array($raw) ? (string) ($raw['date'] ?? '') : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? substr($date, 0, 10) : null;
    }

    /**
     * @return list<string>
     */
    private function personIds(mixed $raw): array
    {
        $persons = is_array($raw) && is_array($raw['personsAndTeams'] ?? null) ? $raw['personsAndTeams'] : [];

        return array_values(array_map(fn (array $person): string => (string) $person['id'],
            array_filter($persons, fn (mixed $person): bool => is_array($person) && ($person['kind'] ?? 'person') === 'person' && isset($person['id']))));
    }

    /**
     * @return list<string>
     */
    private function linkedIds(mixed $raw): array
    {
        $links = is_array($raw) && is_array($raw['linkedPulseIds'] ?? null) ? $raw['linkedPulseIds'] : [];

        return array_values(array_map(fn (array $link): string => (string) $link['linkedPulseId'],
            array_filter($links, fn (mixed $link): bool => is_array($link) && isset($link['linkedPulseId']))));
    }

    /**
     * @param  list<?int>  $ids
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        return collect($ids)->filter()->map(fn (int $id): int => $id)->unique()->sort()->values()->all();
    }

    /**
     * Primeiro valor escalar entre as chaves (ou o próprio valor, se já for texto).
     *
     * @param  list<string>  $keys
     */
    private function scalar(mixed $raw, array $keys): string
    {
        if (is_scalar($raw)) {
            return trim((string) $raw);
        }
        foreach ($keys as $key) {
            if (is_array($raw) && isset($raw[$key]) && is_scalar($raw[$key])) {
                return trim((string) $raw[$key]);
            }
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private function labels(?string $columnId): array
    {
        return $this->labels[(string) $columnId] ??= MondayItemMapper::statusLabels($this->columns, $columnId);
    }
}
