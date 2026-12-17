<?php

namespace App\Services;

use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\TaskEvent;
use App\Support\SprintRules;
use App\Support\TaskStatuses;
use App\TaskBoard;
use Carbon\CarbonImmutable;

/**
 * Reconstitui o estado dos cards pelo histórico da fonte do snapshot: eventos próprios ou log copiado do Monday.
 * Sem eventos para um campo, vale o valor atual do card. O histórico só existe a partir do primeiro evento copiado.
 */
class SprintTimeline
{
    /** Campos de status/rótulo reconstituídos pelo texto do rótulo. */
    private const LABEL_FIELDS = ['Status', 'Planejada', 'Tipo', 'Prioridade'];

    /** Campos numéricos reconstituídos pelo valor. */
    private const NUMBER_FIELDS = ['EstH', 'RealH'];

    /** Dias úteis de planejamento: a linha de base do escopo é o fim do último deles. */
    public const PLANNING_DAYS = 2;

    /**
     * Origem dos eventos gravados pela migração dos 12 status (nome antigo → novo). Eles mantêm o nome antigo legível
     * nas sprints encerradas, mas não são entrega nem mudança de etapa: ficam fora do throughput e da idade do status.
     */
    public const MIGRATION_SOURCE = 'migration';

    /** @var array<string, array<string, list<array{at: CarbonImmutable, before: mixed, after: mixed, hasBefore: bool, source?: ?string}>>> */
    private array $changes = [];

    /** @var array<string, CarbonImmutable> */
    private array $createdAt = [];

    /** @var array<string, CarbonImmutable> */
    private array $deletedAt = [];

    /** @var array<string, string> */
    private array $eventNames = [];

    private ?CarbonImmutable $syncedAt = null;

    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    /** @var array<string, list<int>> */
    private array $currentSprints = [];

    /** @var array<string, array{Board: string, Archived: bool, Deleted: bool}> */
    private array $visibility = [];

    private ?CarbonImmutable $historyStart = null;

    /**
     * @param  array{source?: string, rows: list<array<string, mixed>>, historyRows?: list<array<string, mixed>>, sprints?: list<array<string, mixed>>, sprintItems?: array<string, int>, labels?: array<string, array<string, string>>, syncedAt?: string}  $snapshot
     * @param  array<string, string>  $columnMap
     * @param  iterable<MondayActivityEvent|TaskEvent>  $events  eventos ordenados por occurred_at
     */
    public function __construct(private array $snapshot, array $columnMap, iterable $events)
    {
        $this->syncedAt = isset($snapshot['syncedAt']) ? CarbonImmutable::parse($snapshot['syncedAt'])->utc() : null;
        $currentIds = array_fill_keys(array_column($snapshot['rows'], 'Id'), true);
        foreach ([...$snapshot['rows'], ...($snapshot['historyRows'] ?? [])] as $row) {
            $id = (string) ($row['Id'] ?? '');
            if ($id === '') {
                continue;
            }
            $this->rows[$id] ??= $row;
            if (! isset($row['CurrentBoard']) || ! isset($currentIds[$id])) {
                $this->currentSprints[$id][] = (int) $row['Sprint'];
            }
            if (($snapshot['source'] ?? '') === 'metrics' && isset($row['CurrentBoard'])) {
                $this->visibility[$id] = ['Board' => $row['CurrentBoard'], 'Archived' => (bool) $row['Archived'], 'Deleted' => (bool) $row['Deleted']];
                if (! empty($row['CriadoEm'])) {
                    $this->createdAt[$id] = CarbonImmutable::parse($row['CriadoEm'])->utc();
                }
            }
        }
        $fieldByColumn = [];
        foreach ([...self::LABEL_FIELDS, ...self::NUMBER_FIELDS, 'Sprint'] as $field) {
            if (! empty($columnMap[$field])) {
                $fieldByColumn[$columnMap[$field]] = $field;
            }
        }
        foreach ($events as $event) {
            if ($event instanceof TaskEvent) {
                $this->recordTask($event);
            } else {
                $this->record($event, $fieldByColumn);
            }
        }
    }

    public static function fromDatabase(array $snapshot, MondayConnection $connection): self
    {
        if (($snapshot['source'] ?? '') === 'metrics') {
            $snapshot['historyRows'] = app(TaskSnapshotService::class)->historyRows();
            $events = TaskEvent::query()->whereIn('task_id', array_unique(array_column($snapshot['historyRows'], 'TaskId')))
                ->whereIn('field', ['created', 'status', 'planned', 'type', 'priority', 'estimate_hours', 'real_hours', 'sprints', 'board', 'archived_at', 'deleted', 'restored'])
                ->orderBy('occurred_at')->orderBy('id')->get();

            return new self($snapshot, [], $events);
        }

        $events = MondayActivityEvent::query()
            ->where('board_id', (string) $connection->board_id)
            ->where('item_id', '!=', '')
            ->orderBy('occurred_at')
            ->get(['item_id', 'event', 'column_id', 'previous_value', 'value', 'data', 'occurred_at']);

        return new self($snapshot, $connection->column_map ?? [], $events);
    }

    /** Primeiro momento coberto pelo histórico copiado; antes dele vale o estado atual. */
    public function historyStart(): ?CarbonImmutable
    {
        return $this->historyStart;
    }

    /**
     * Estado do card no momento informado, ou null se o card ainda não existia.
     *
     * @return array<string, mixed>|null
     */
    public function stateAt(string $itemId, CarbonImmutable $at): ?array
    {
        if (! $this->existsAt($itemId, $at)) {
            return null;
        }
        $row = $this->rows[$itemId] ?? ['Id' => $itemId, 'Nome' => $this->eventNames[$itemId] ?? 'Card sem dados atuais', 'Status' => '', 'Url' => ''];
        foreach ([...self::LABEL_FIELDS, ...self::NUMBER_FIELDS] as $field) {
            $row[$field] = $this->valueAt($itemId, $field, $at, $row[$field] ?? null);
        }

        return $row;
    }

    public function isMemberAt(string $itemId, int $sprint, CarbonImmutable $at): bool
    {
        if (! $this->existsAt($itemId, $at)) {
            return false;
        }
        // Do momento do sync em diante, vale o que o Monday mostra agora.
        if ($this->syncedAt !== null && $at->gte($this->syncedAt)) {
            return in_array($sprint, $this->currentSprints[$itemId] ?? [], true);
        }

        return in_array($sprint, $this->valueAt($itemId, 'Sprint', $at, $this->currentSprints[$itemId] ?? []), true);
    }

    /**
     * Cards que estão ou já estiveram na sprint.
     *
     * @return list<string>
     */
    public function candidates(int $sprint): array
    {
        $ids = [];
        foreach ($this->currentSprints as $id => $sprints) {
            if (in_array($sprint, $sprints, true)) {
                $ids[$id] = true;
            }
        }
        foreach ($this->changes as $id => $fields) {
            foreach ($fields['Sprint'] ?? [] as $change) {
                if (in_array($sprint, (array) $change['before'], true) || in_array($sprint, (array) $change['after'], true)) {
                    $ids[$id] = true;
                }
            }
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * Cards da sprint no momento informado, com o estado daquele momento.
     *
     * @return array<string, array<string, mixed>>
     */
    public function membersAt(int $sprint, CarbonImmutable $at): array
    {
        $members = [];
        foreach ($this->candidates($sprint) as $id) {
            if ($this->isMemberAt($id, $sprint, $at) && ($state = $this->stateAt($id, $at)) !== null) {
                $members[$id] = $state;
            }
        }

        return $members;
    }

    /**
     * Série diária (fim de cada dia útil) de escopo e entregas da sprint, até hoje,
     * também separada em planejado, não planejado e suporte conforme o card estava naquele dia.
     *
     * @return list<array{date: string, scope: int, done: int, scopeHours: float, doneHours: float, categories: array<string, array{scope: int, done: int, scopeHours: float, doneHours: float}>}>
     */
    public function burnup(int $sprint, string $start, string $end, ?string $today = null): array
    {
        $today ??= SprintRules::today();
        $points = [];
        foreach (SprintRules::workingDays($start, min($end, $today)) as $day) {
            $scope = $done = 0;
            $scopeHours = $doneHours = 0.0;
            $categories = array_fill_keys(['planned', 'unplanned', 'support'], ['scope' => 0, 'done' => 0, 'scopeHours' => 0.0, 'doneHours' => 0.0]);
            foreach ($this->membersAt($sprint, SprintRules::endOfDay($day)) as $state) {
                if (SprintRules::isRemoved($state['Status'] ?? '')) {
                    continue;
                }
                $category = SprintRules::category($state['Tipo'] ?? '', $state['Planejada'] ?? '');
                $hours = (float) ($state['EstH'] ?? 0);
                $scope++;
                $categories[$category]['scope']++;
                $categories[$category]['scopeHours'] += $hours;
                $scopeHours += $hours;
                if (SprintRules::isDone($state['Status'] ?? '')) {
                    $done++;
                    $categories[$category]['done']++;
                    $categories[$category]['doneHours'] += $hours;
                    $doneHours += $hours;
                }
            }
            $categories = array_map(fn (array $totals): array => [...$totals, 'scopeHours' => round($totals['scopeHours'], 2), 'doneHours' => round($totals['doneHours'], 2)], $categories);
            $points[] = ['date' => $day, 'scope' => $scope, 'done' => $done, 'scopeHours' => round($scopeHours, 2), 'doneHours' => round($doneHours, 2), 'categories' => $categories];
        }

        return $points;
    }

    /**
     * Escopo adicionado e retirado depois da linha de base (fim do último dia útil de planejamento).
     *
     * @return array{baselineDate: ?string, baseline: int, added: list<array<string, mixed>>, removed: list<array<string, mixed>>}
     */
    public function scopeChanges(int $sprint, string $start, string $end, ?string $today = null): array
    {
        $today ??= SprintRules::today();
        $days = SprintRules::workingDays($start, $end);
        if ($days === [] || $days[0] > $today) {
            return ['baselineDate' => null, 'baseline' => 0, 'added' => [], 'removed' => []];
        }
        $baselineDay = $days[min(self::PLANNING_DAYS, count($days)) - 1];
        if ($baselineDay > $today) {
            $baselineDay = $days[0];
        }
        $baselineAt = SprintRules::endOfDay($baselineDay);
        $now = SprintRules::endOfDay(min($end, $today));
        $baseline = array_filter($this->membersAt($sprint, $baselineAt), fn (array $state): bool => ! SprintRules::isRemoved($state['Status'] ?? ''));
        $current = $this->membersAt($sprint, $now);
        $added = $removed = [];
        foreach ($current as $id => $state) {
            if (! isset($baseline[$id]) && ! SprintRules::isRemoved($state['Status'] ?? '')) {
                $added[] = $this->summary($state) + ['changedAt' => $this->enteredAt($id, $sprint, $baselineAt)?->toIso8601String()];
            }
        }
        foreach ($baseline as $id => $state) {
            if (! isset($current[$id])) {
                $removed[] = $this->summary($state) + ['reason' => 'Saiu da sprint'];
            } elseif (SprintRules::isRemoved($current[$id]['Status'] ?? '')) {
                $removed[] = $this->summary($current[$id]) + ['reason' => 'Status '.$current[$id]['Status']];
            }
        }

        return ['baselineDate' => $baselineDay, 'baseline' => count($baseline), 'added' => $added, 'removed' => $removed];
    }

    /**
     * Há quanto tempo cada card aberto da sprint está no status atual (dias úteis completos desde a última mudança).
     *
     * @return list<array<string, mixed>>
     */
    public function statusAges(int $sprint, ?string $today = null): array
    {
        $today ??= SprintRules::today();
        $now = SprintRules::endOfDay($today);
        $ages = [];
        foreach ($this->membersAt($sprint, $now) as $id => $state) {
            if (! SprintRules::isOpen($state['Status'] ?? '')) {
                continue;
            }
            $since = $this->statusSince($id, (string) ($state['Status'] ?? ''), $now);
            $sinceDate = $since?->setTimezone(SprintRules::TIMEZONE)->toDateString();
            $ages[] = $this->summary($state) + [
                'since' => $sinceDate,
                'workingDays' => $sinceDate === null ? null : max(0, count(SprintRules::workingDays($sinceDate, $today)) - 1),
                'knownSince' => $sinceDate !== null,
                'blocked' => SprintRules::isBlocked($state['Status'] ?? ''),
                'notStarted' => SprintRules::isNotStarted($state['Status'] ?? ''),
            ];
        }
        usort($ages, fn (array $a, array $b): int => ($b['workingDays'] ?? PHP_INT_MAX) <=> ($a['workingDays'] ?? PHP_INT_MAX));

        return $ages;
    }

    /**
     * Cards concluídos (passaram a "Concluído" ou, no histórico, "Implementado") por dia útil, nos dias úteis anteriores
     * a hoje cobertos pelo histórico. Os eventos da migração de status não contam como entrega.
     *
     * @return list<int>
     */
    public function dailyThroughput(int $workingDays = 60, ?string $today = null): array
    {
        $today ??= SprintRules::today();
        if ($this->historyStart === null) {
            return [];
        }
        $first = $this->historyStart->setTimezone(SprintRules::TIMEZONE)->addDay()->toDateString();
        $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();
        $days = array_slice(SprintRules::workingDays($first, $yesterday), -$workingDays);
        $counts = array_fill_keys($days, 0);
        foreach ($this->changes as $fields) {
            foreach ($fields['Status'] ?? [] as $change) {
                if (self::isMigration($change)) {
                    continue;
                }
                $day = $change['at']->setTimezone(SprintRules::TIMEZONE)->toDateString();
                if (isset($counts[$day]) && SprintRules::isDone($change['after']) && ! ($change['hasBefore'] && SprintRules::isDone($change['before']))) {
                    $counts[$day]++;
                }
            }
        }

        return array_values($counts);
    }

    /**
     * Congela as sprints encerradas no estado do último dia: status, horas e escopo voltam ao que eram no fim da sprint.
     * Sprints que terminaram antes do início do histórico ficam com o estado atual.
     * Cada linha leva "Arrastado" (ver carriedOverFlags).
     *
     * @return list<array<string, mixed>>
     */
    public function frozenRows(?string $today = null): array
    {
        $today ??= SprintRules::today();
        $closed = [];
        foreach ($this->effectiveEnds() as $sprint => $end) {
            if ($end < $today && $this->historyStart !== null && SprintRules::endOfDay($end)->gte($this->historyStart)) {
                $closed[$sprint] = $end;
            }
        }
        $rows = [];
        foreach ($this->snapshot['rows'] as $row) {
            if (! isset($closed[(int) $row['Sprint']]) || ($row['Id'] ?? '') === '') {
                $rows[] = $row;
            }
        }
        foreach ($closed as $sprint => $end) {
            foreach ($this->membersAt($sprint, SprintRules::endOfDay($end)) as $state) {
                $rows[] = [...$state, 'Sprint' => $sprint, 'AsOf' => $end];
            }
        }

        return $this->carriedOverFlags($rows);
    }

    /**
     * Marca "Arrastado" nas linhas: na sprint imediatamente anterior existe outro card com o mesmo nome (sem o
     * "(copy)"), ainda inacabado, e um dos dois é a cópia "(copy)". É assim que o time arrasta: a parte inacabada fica
     * como cópia na sprint anterior e o card segue na atual. Card só desvinculado de uma sprint e vinculado à seguinte
     * voltou para o backlog e não é arrastado. As cópias costumam nascer na planning, depois do fim da sprint anterior,
     * então a busca também olha as linhas atuais do Monday, além das congeladas.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function carriedOverFlags(array $rows): array
    {
        $cards = [];
        foreach ([...$this->snapshot['rows'], ...$rows] as $row) {
            $cards[($row['Id'] ?? '').'|'.(int) $row['Sprint']] = $row;
        }
        $sprints = array_values(array_unique(array_map(fn (array $row): int => (int) $row['Sprint'], $cards)));
        sort($sprints);
        $byName = [];
        foreach ($cards as $card) {
            $byName[self::baseName((string) ($card['Nome'] ?? ''))][(int) $card['Sprint']][] = $card;
        }

        return array_map(function (array $row) use ($sprints, $byName): array {
            $earlier = array_filter($sprints, fn (int $sprint): bool => $sprint < (int) $row['Sprint']);
            $name = (string) ($row['Nome'] ?? '');
            $base = self::baseName($name);
            $carried = $earlier !== [] && $base !== '' && collect($byName[$base][max($earlier)] ?? [])->contains(
                fn (array $card): bool => ($card['Id'] ?? '') !== ($row['Id'] ?? '')
                    && (self::isCopy($name) || self::isCopy((string) ($card['Nome'] ?? '')))
                    && ! SprintRules::isDone($card['Status'] ?? ''));

            return [...$row, 'Arrastado' => $carried];
        }, $rows);
    }

    /** Nome do card sem os "(copy)" do Monday, em minúsculas e com os espaços normalizados. */
    private static function baseName(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\(copy\)/iu', ' ', $name))));
    }

    private static function isCopy(string $name): bool
    {
        return (bool) preg_match('/\(copy\)/i', $name);
    }

    /**
     * Fim efetivo de cada sprint: o dia em que a sprint seguinte começa, inclusive. É o dia da planning, em que o time
     * ainda fecha a sprint anterior (aprovações de QA, cards implementados, cópias dos arrastados), mesmo quando o
     * cronograma do Monday termina antes.
     *
     * @return array<int, string>
     */
    public function effectiveEnds(): array
    {
        $sprints = collect($this->snapshot['sprints'] ?? [])->filter(fn (array $dates): bool => ! empty($dates['start']) && ! empty($dates['end']))->sortBy('start')->values();
        $ends = [];
        foreach ($sprints as $index => $dates) {
            $next = $sprints->get($index + 1);
            $ends[(int) $dates['number']] = max($dates['end'], $next ? CarbonImmutable::parse($next['start'])->toDateString() : $dates['end']);
        }

        return $ends;
    }

    /** @return array{id: string, name: string, status: string, owner: string, priority: string, url: string, estimate: ?float, planned: string, type: string} */
    public function summary(array $state): array
    {
        return [
            'id' => (string) ($state['Id'] ?? ''),
            'name' => (string) ($state['Nome'] ?? ''),
            'status' => (string) ($state['Status'] ?? ''),
            'owner' => (string) ($state['Responsavel'] ?? ''),
            'priority' => (string) ($state['Prioridade'] ?? ''),
            'url' => (string) ($state['Url'] ?? ''),
            'estimate' => isset($state['EstH']) ? (float) $state['EstH'] : null,
            'planned' => (string) ($state['Planejada'] ?? ''),
            'type' => (string) ($state['Tipo'] ?? ''),
        ];
    }

    /** O card já tinha sido criado e ainda não tinha sido excluído no momento informado. */
    private function existsAt(string $itemId, CarbonImmutable $at): bool
    {
        if (isset($this->visibility[$itemId])) {
            foreach ($this->visibility[$itemId] as $field => $current) {
                $value = $this->valueAt($itemId, $field, $at, $current);
                if (($field === 'Board' && $value !== TaskBoard::Tasks->value) || ($field !== 'Board' && $value)) {
                    return false;
                }
            }
        }

        return ! (isset($this->createdAt[$itemId]) && $this->createdAt[$itemId]->gt($at))
            && ! (isset($this->deletedAt[$itemId]) && $this->deletedAt[$itemId]->lte($at));
    }

    private function valueAt(string $itemId, string $field, CarbonImmutable $at, mixed $current): mixed
    {
        $changes = $this->changes[$itemId][$field] ?? [];
        // Do momento do sync em diante, parte do que o Monday mostra agora: o log copiado pode estar atrasado.
        if ($this->syncedAt !== null && $at->gte($this->syncedAt)) {
            $value = $current;
            foreach ($changes as $change) {
                if ($change['at']->gt($at)) {
                    break;
                }
                if ($change['at']->gt($this->syncedAt)) {
                    $value = $change['after'];
                }
            }

            return $value;
        }
        $value = null;
        $found = false;
        foreach ($changes as $change) {
            if ($change['at']->gt($at)) {
                return $found ? $value : ($change['hasBefore'] ? $change['before'] : $current);
            }
            $value = $change['after'];
            $found = true;
        }

        return $found ? $value : $current;
    }

    /** Criação do card pelo log copiado; null se foi criado antes do início do histórico. */
    public function createdAt(string $itemId): ?CarbonImmutable
    {
        return $this->createdAt[$itemId] ?? null;
    }

    /**
     * Quando o card entrou no status informado, pela última mudança de status no log. Se o Monday já mostra
     * um status diferente do último registrado, a mudança aconteceu depois do log: vale o horário do sync.
     * Sem nenhuma mudança de status no log, retorna null. A troca de nome feita pela migração (ex.: "Em progresso" →
     * "Em andamento") não é mudança de status: o evento é ignorado e os nomes antigo e novo valem como o mesmo.
     */
    public function enteredStatusAt(string $itemId, string $status, CarbonImmutable $at): ?CarbonImmutable
    {
        $last = null;
        foreach ($this->changes[$itemId]['Status'] ?? [] as $change) {
            if ($change['at']->gt($at)) {
                break;
            }
            if (! self::isMigration($change)) {
                $last = $change;
            }
        }
        if ($last === null) {
            return null;
        }
        $changedAfterHistory = $this->syncedAt !== null && $this->syncedAt->gt($last['at']) && $at->gte($this->syncedAt)
            && ! self::sameStatus((string) $last['after'], $status);

        return $changedAfterHistory ? $this->syncedAt : $last['at'];
    }

    /** Mesmo status, pelo texto ou pelo DE/PARA (nome antigo e novo do mesmo status oficial). */
    private static function sameStatus(string $first, string $second): bool
    {
        return SprintRules::normalize($first) === SprintRules::normalize($second) || TaskStatuses::same($first, $second);
    }

    /** @param array{source?: ?string} $change */
    private static function isMigration(array $change): bool
    {
        return ($change['source'] ?? null) === self::MIGRATION_SOURCE;
    }

    /** Desde quando o card está no status informado; sem mudança de status no log, desde a criação. */
    private function statusSince(string $itemId, string $status, CarbonImmutable $at): ?CarbonImmutable
    {
        return $this->enteredStatusAt($itemId, $status, $at) ?? $this->createdAt[$itemId] ?? null;
    }

    /** Quando o card passou a fazer parte da sprint depois da linha de base. */
    private function enteredAt(string $itemId, int $sprint, CarbonImmutable $after): ?CarbonImmutable
    {
        foreach ($this->changes[$itemId]['Sprint'] ?? [] as $change) {
            if ($change['at']->gt($after) && in_array($sprint, (array) $change['after'], true)) {
                return $change['at'];
            }
        }
        $created = $this->createdAt[$itemId] ?? null;

        return $created?->gt($after) ? $created : null;
    }

    /** Eventos próprios já têm valores normalizados; sprints guardam os IDs locais dos vínculos. */
    private function recordTask(TaskEvent $event): void
    {
        $id = (string) $event->task_id;
        $at = CarbonImmutable::parse($event->occurred_at)->utc();
        $this->historyStart ??= $at;
        if ($event->field === 'created') {
            $this->createdAt[$id] ??= $at;

            return;
        }
        $field = [
            'status' => 'Status', 'planned' => 'Planejada', 'type' => 'Tipo', 'priority' => 'Prioridade',
            'estimate_hours' => 'EstH', 'real_hours' => 'RealH', 'sprints' => 'Sprint',
            'board' => 'Board', 'archived_at' => 'Archived', 'deleted' => 'Deleted', 'restored' => 'Deleted',
        ][$event->field] ?? null;
        if ($field === null) {
            return;
        }
        $decode = function (mixed $value) use ($field): mixed {
            if ($field === 'Sprint') {
                return array_values(array_filter(array_map(fn (mixed $sprint): ?int => $this->snapshot['sprintItems'][(string) $sprint] ?? null, (array) $value), fn (?int $number): bool => $number !== null));
            }
            if ($field === 'Archived') {
                return filled($value);
            }
            if (in_array($field, self::NUMBER_FIELDS, true)) {
                return is_numeric($value) ? (float) $value : null;
            }

            return $value;
        };
        $this->changes[$id][$field][] = [
            'at' => $at,
            'before' => $field === 'Deleted' ? $event->field === 'restored' : $decode($event->from_value),
            'after' => $field === 'Deleted' ? $event->field === 'deleted' : $decode($event->to_value),
            'hasBefore' => true,
            'source' => $event->source,
        ];
    }

    /** @param array<string, string> $fieldByColumn */
    private function record(MondayActivityEvent $event, array $fieldByColumn): void
    {
        $id = (string) $event->item_id;
        $at = CarbonImmutable::parse($event->occurred_at, 'UTC');
        $this->historyStart ??= $at;
        $this->eventNames[$id] ??= (string) ($event->data['pulse_name'] ?? '');
        if ($event->event === 'create_pulse') {
            $this->createdAt[$id] ??= $at;

            return;
        }
        if ($event->event === 'delete_pulse') {
            $this->deletedAt[$id] = $at;

            return;
        }
        $field = $fieldByColumn[(string) $event->column_id] ?? null;
        if ($field === null || ! in_array($event->event, ['update_column_value', 'batch_change_pulses_column_value'], true)) {
            return;
        }
        $isBatch = $event->event === 'batch_change_pulses_column_value';
        if ($isBatch && $event->value === null) {
            return;
        }
        $this->changes[$id][$field][] = [
            'at' => $at,
            'before' => $this->decode($field, (string) $event->column_id, $event->previous_value),
            'after' => $this->decode($field, (string) $event->column_id, $event->value),
            'hasBefore' => ! $isBatch,
        ];
    }

    private function decode(string $field, string $columnId, mixed $value): mixed
    {
        if ($field === 'Sprint') {
            $numbers = [];
            foreach ((is_array($value) ? $value['linkedPulseIds'] ?? [] : []) as $link) {
                $number = $this->snapshot['sprintItems'][(string) ($link['linkedPulseId'] ?? '')] ?? null;
                if ($number !== null) {
                    $numbers[] = (int) $number;
                }
            }

            return $numbers;
        }
        if (in_array($field, self::NUMBER_FIELDS, true)) {
            return is_array($value) && is_numeric($value['value'] ?? null) ? (float) $value['value'] : null;
        }
        if (! is_array($value)) {
            return '';
        }

        return (string) ($value['label']['text'] ?? (isset($value['index']) ? $this->snapshot['labels'][$columnId][(string) $value['index']] ?? '' : ''));
    }
}
