<?php

namespace App\Mcp\Support;

use App\Models\MondayConnection;
use App\Services\MondaySnapshotService;
use App\Support\SprintRules;
use App\Support\TaskStatuses;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Cards dos quadros Funil de Demandas, Backlog e Tarefas num formato só, lidos dos dados que o Metrics já guarda do
 * Monday (o snapshot do Tarefas e os quadros das abas Roadmap e Backlog). Antes de devolver, atualiza o quadro cujo
 * dado passou da idade máxima (mcp.freshness_seconds), com a trava que já evita duas buscas no mesmo quadro; se a
 * atualização falhar, devolve o dado salvo marcado como desatualizado.
 */
final class BoardCatalog
{
    public const FUNNEL = 'funil';

    public const BACKLOG = 'backlog';

    public const TASKS = 'tarefas';

    public const BOARDS = [self::FUNNEL, self::BACKLOG, self::TASKS];

    /** Grupos de status normalizados, na ordem do fluxo. */
    public const STATUS_GROUPS = ['pendente', 'planejado', 'andamento', 'concluido', 'removido'];

    /**
     * Grupo de cada um dos 12 status oficiais: Triagem e Aguardando informações = pendente; Roadmap, Priorizado, Backlog
     * e A fazer = planejado (a fazer); Em andamento, Em QA e Bloqueado = andamento; Concluído; Cancelado = removido.
     */
    private const GROUP_OF_STATUS = [
        TaskStatuses::NEW => 'pendente',
        TaskStatuses::IN_ANALYSIS => 'pendente',
        TaskStatuses::AWAITING_INFO => 'pendente',
        TaskStatuses::ROADMAP => 'planejado',
        TaskStatuses::PRIORITIZED => 'planejado',
        TaskStatuses::BACKLOG => 'planejado',
        TaskStatuses::TO_DO => 'planejado',
        TaskStatuses::IN_PROGRESS => 'andamento',
        TaskStatuses::IN_QA => 'andamento',
        TaskStatuses::BLOCKED => 'andamento',
        TaskStatuses::DONE => 'concluido',
        TaskStatuses::CANCELED => 'removido',
    ];

    /** Aba do Metrics que guarda cada quadro de demandas. */
    private const TABS = [self::FUNNEL => 'roadmap', self::BACKLOG => 'backlog'];

    /** Nomes curtos demais ligariam cards diferentes ("Daily", "Ajuste"); abaixo disso, só vale a coluna de relação. */
    private const MIN_NAME_LINK = 8;

    public function __construct(private MondaySnapshotService $snapshots) {}

    /**
     * Cards dos quadros pedidos e a situação da sincronização de cada um. Com $refresh desligado (páginas seguintes de
     * uma listagem), usa o dado salvo sem atualizar, para a paginação não mudar no meio.
     *
     * @param  list<string>  $boards
     * @return array{items: list<array<string, mixed>>, sync: array<string, array{lastSuccessfulSync: ?string, ageSeconds: ?int, refreshTriggered: bool, status: string, stale: bool, reason: ?string}>, sprints: list<array{number: int, start: string, end: string}>, names: array<string, string>, statusLabels: array<string, list<string>>, version: string}
     */
    public function load(MondayConnection $connection, array $boards, bool $refresh = true): array
    {
        $items = [];
        $sync = [];
        $sprints = [];
        $names = [];
        $labels = [];
        foreach (self::BOARDS as $board) {
            if (! in_array($board, $boards, true)) {
                continue;
            }
            [$data, $sync[$board]] = $board === self::TASKS ? $this->tasks($connection, $refresh) : $this->tab($connection, $board, $refresh);
            $names[$board] = (string) ($data['boardName'] ?? '');
            $labels[$board] = array_values(array_column($data['statusOptions'] ?? [], 'label'));
            if ($board === self::TASKS) {
                $sprints = array_values(array_map(fn (array $sprint): array => ['number' => (int) $sprint['number'], 'start' => (string) $sprint['start'], 'end' => (string) $sprint['end']], $data['sprints'] ?? []));
                array_push($items, ...$this->taskItems($data));
            } else {
                array_push($items, ...array_map(fn (array $row): array => $this->tabItem($board, $row), $data['rows'] ?? []));
            }
        }

        return ['items' => $items, 'sync' => $sync, 'sprints' => $sprints, 'names' => $names, 'statusLabels' => $labels, 'version' => sha1(json_encode(array_map(fn (array $meta): ?string => $meta['lastSuccessfulSync'], $sync)))];
    }

    /**
     * Como load(), com a demanda (demandId) de cada card. Os vínculos dependem dos três quadros: os que não foram pedidos
     * entram só para ligar os cards, com o dado salvo e sem atualizar.
     *
     * @param  list<string>  $boards
     * @return array{items: list<array<string, mixed>>, sync: array<string, array{lastSuccessfulSync: ?string, ageSeconds: ?int, refreshTriggered: bool, status: string, stale: bool, reason: ?string}>, sprints: list<array{number: int, start: string, end: string}>, names: array<string, string>, statusLabels: array<string, list<string>>, version: string}
     */
    public function loadWithDemands(MondayConnection $connection, array $boards, bool $refresh = true): array
    {
        $loaded = $this->load($connection, $boards, $refresh);
        $others = [];
        foreach (array_diff(self::BOARDS, $boards) as $board) {
            try {
                array_push($others, ...$this->load($connection, [$board], refresh: false)['items']);
            } catch (RuntimeException) {
                // Quadro não configurado: os vínculos ficam só entre os quadros que existem.
            }
        }
        $demands = self::demands([...$loaded['items'], ...$others]);
        $loaded['items'] = array_map(fn (array $item): array => [...$item, 'demandId' => $demands[$item['id']] ?? $item['id']], $loaded['items']);

        return $loaded;
    }

    /**
     * Grupo de status normalizado. A regra é a mesma nos três quadros e segue os 12 status oficiais; um nome antigo (dos
     * dados do Monday guardados antes da simplificação) vale pelo status oficial equivalente (TaskStatuses::canonical).
     * Sem status = pendente; um nome desconhecido fica em andamento (Recusado = removido).
     */
    public static function statusGroup(string $board, ?string $status): string
    {
        $canonical = TaskStatuses::canonical($status);
        if ($canonical !== null) {
            return self::GROUP_OF_STATUS[$canonical];
        }

        return match (SprintRules::normalize($status)) {
            '' => 'pendente',
            'recusado' => 'removido',
            default => 'andamento',
        };
    }

    /**
     * Regras dos grupos de status, para a resposta explicar a normalização.
     *
     * @return array<string, string>
     */
    public static function statusRules(): array
    {
        $byGroup = [];
        foreach (self::GROUP_OF_STATUS as $status => $group) {
            $byGroup[$group][] = $status;
        }
        $rule = implode('; ', array_map(fn (string $group): string => implode(', ', $byGroup[$group])." = {$group}", self::STATUS_GROUPS))
            .'. Sem status = pendente. Nomes antigos valem pelo status oficial equivalente (ex.: Em progresso = Em andamento, QA - Testes = Em QA, Implementado = Concluído, Descontinuado = Cancelado).';

        return array_fill_keys(self::BOARDS, $rule);
    }

    /**
     * Demanda de cada card: cards ligados pela coluna de relação ou, entre quadros diferentes, pelo mesmo nome (sem
     * "(copy)", maiúsculas e acentos) formam uma demanda só. A chave é o menor id do grupo.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, string> id do card => id da demanda
     */
    public static function demands(array $items): array
    {
        $parent = [];
        $find = function (string $id) use (&$parent, &$find): string {
            if (($parent[$id] ?? $id) === $id) {
                return $id;
            }

            return $parent[$id] = $find($parent[$id]);
        };
        $union = function (string $a, string $b) use (&$parent, $find): void {
            [$rootA, $rootB] = [$find($a), $find($b)];
            if ($rootA !== $rootB) {
                [$low, $high] = (int) $rootA <= (int) $rootB ? [$rootA, $rootB] : [$rootB, $rootA];
                $parent[$high] = $low;
            }
        };

        $known = [];
        foreach ($items as $item) {
            $known[$item['id']] = true;
            $parent[$item['id']] ??= $item['id'];
        }
        $byName = [];
        foreach ($items as $item) {
            foreach ($item['links'] as $linked) {
                if (isset($known[$linked])) {
                    $union($item['id'], $linked);
                }
            }
            $name = self::linkName($item['name']);
            if (mb_strlen($name) >= self::MIN_NAME_LINK) {
                $byName[$name][$item['board']][] = $item['id'];
            }
        }
        foreach ($byName as $boards) {
            if (count($boards) < 2) {
                continue;
            }
            $ids = array_merge(...array_values($boards));
            foreach ($ids as $id) {
                $union($ids[0], $id);
            }
        }

        $demands = [];
        foreach (array_keys($known) as $id) {
            $demands[(string) $id] = $find((string) $id);
        }

        return $demands;
    }

    private static function linkName(string $name): string
    {
        $base = preg_replace('/\(\s*copy\s*\)|\(\s*c[oó]pia\s*\)/iu', ' ', $name);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', SprintRules::normalize($base)));
    }

    /**
     * @return array{0: array<string, mixed>, 1: array{lastSuccessfulSync: ?string, ageSeconds: ?int, refreshTriggered: bool, status: string, stale: bool, reason: ?string}}
     */
    private function tasks(MondayConnection $connection, bool $refresh): array
    {
        $saved = Cache::get(MondaySnapshotService::CACHE_KEY);
        if (! $refresh && is_array($saved)) {
            return [$saved, $this->meta($saved['syncedAt'] ?? null, false, null)];
        }
        try {
            $data = $this->snapshots->current($connection, $this->freshness());

            return [$data, $this->meta($data['syncedAt'] ?? null, $this->snapshots->fetchedFresh, null)];
        } catch (Throwable $exception) {
            return $this->fallback($saved, 'Tarefas', $exception);
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: array{lastSuccessfulSync: ?string, ageSeconds: ?int, refreshTriggered: bool, status: string, stale: bool, reason: ?string}}
     */
    private function tab(MondayConnection $connection, string $board, bool $refresh): array
    {
        $tab = self::TABS[$board];
        $label = $board === self::FUNNEL ? 'Funil de Demandas' : 'Backlog';
        if (blank($connection->{MondaySnapshotService::BOARD_TABS[$tab]})) {
            throw new RuntimeException("O quadro {$label} não está configurado no Metrics.");
        }
        $saved = Cache::get(MondaySnapshotService::BOARD_TAB_CACHE.$tab);
        try {
            $this->snapshots->fetchedFresh = false;
            $data = $this->snapshots->boardTab($connection, $tab, $this->freshness());
            if ($refresh && $this->snapshots->stale) {
                $data = $this->snapshots->boardTab($connection, $tab, $this->freshness(), force: true);
            }

            return [$data, $this->meta($data['syncedAt'] ?? null, $this->snapshots->fetchedFresh, null)];
        } catch (Throwable $exception) {
            return $this->fallback($saved, $label, $exception);
        }
    }

    /**
     * Dado salvo quando o Monday falhou: segue a resposta, marcado como desatualizado. Sem nada salvo, não há o que responder.
     *
     * @return array{0: array<string, mixed>, 1: array{lastSuccessfulSync: ?string, ageSeconds: ?int, refreshTriggered: bool, status: string, stale: bool, reason: ?string}}
     */
    private function fallback(mixed $saved, string $label, Throwable $exception): array
    {
        report($exception);
        if (! is_array($saved) || ! isset($saved['syncedAt'])) {
            throw new RuntimeException("Não foi possível ler o quadro {$label} do Monday: {$exception->getMessage()}");
        }

        return [$saved, $this->meta($saved['syncedAt'], true, 'A atualização no Monday falhou: '.$exception->getMessage())];
    }

    /**
     * @return array{lastSuccessfulSync: ?string, ageSeconds: ?int, refreshTriggered: bool, status: string, stale: bool, reason: ?string}
     */
    private function meta(?string $syncedAt, bool $refreshTriggered, ?string $failure): array
    {
        $age = $syncedAt === null ? null : max(0, (int) Carbon::parse($syncedAt)->diffInSeconds(now(), false));
        $stale = $failure !== null || $age === null || $age > $this->freshness();

        return [
            'lastSuccessfulSync' => $syncedAt,
            'ageSeconds' => $age,
            'refreshTriggered' => $refreshTriggered,
            'status' => $stale ? 'stale' : 'fresh',
            'stale' => $stale,
            'reason' => $failure ?? ($stale ? 'Dados com mais de '.$this->freshness().' segundos (página seguinte de uma listagem usa o mesmo dado da primeira).' : null),
        ];
    }

    private function freshness(): int
    {
        return max(60, (int) config('mcp.freshness_seconds', 300));
    }

    /**
     * Um item por card do Tarefas: o snapshot repete o card em cada sprint por que passou; os campos vêm da última.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function taskItems(array $data): array
    {
        $cards = [];
        foreach ([...($data['rows'] ?? []), ...($data['unassignedSupport'] ?? []), ...($data['backlog'] ?? [])] as $row) {
            $id = (string) ($row['Id'] ?? '');
            if ($id === '') {
                continue;
            }
            $sprint = isset($row['Sprint']) ? (int) $row['Sprint'] : null;
            $current = $cards[$id] ?? null;
            $sprints = array_values(array_unique(array_filter([...($current['sprints'] ?? []), $sprint])));
            sort($sprints);
            if ($current === null || ($sprint !== null && $sprint >= max($current['sprints'] ?: [0]))) {
                $cards[$id] = $this->item(self::TASKS, $row, [
                    'sprints' => $sprints,
                    'realHours' => $row['RealH'] ?? null,
                    'epic' => ($row['Epico'] ?? '') ?: null,
                ]);
            } else {
                $cards[$id]['sprints'] = $sprints;
            }
        }

        return array_values($cards);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function tabItem(string $board, array $row): array
    {
        return $this->item($board, $row, [
            'sprints' => [],
            'group' => ($row['Grupo'] ?? '') ?: null,
            'origin' => ($row['Origem'] ?? '') ?: null,
            'module' => ($row['Modulo'] ?? '') ?: null,
            'requester' => ($row['Solicitante'] ?? '') ?: null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function item(string $board, array $row, array $extra): array
    {
        $status = (string) ($row['Status'] ?? '');

        return [
            'board' => $board,
            'id' => (string) $row['Id'],
            'name' => (string) ($row['Nome'] ?? ''),
            'url' => ($row['Url'] ?? '') ?: null,
            'status' => $status,
            'statusGroup' => self::statusGroup($board, $status),
            'type' => (string) ($row['Tipo'] ?? ''),
            'client' => trim((string) ($row['Cliente'] ?? '')),
            'responsible' => (string) ($row['Responsavel'] ?? ''),
            'priority' => (string) ($row['Prioridade'] ?? ''),
            'createdAt' => ($row['CriadoEm'] ?? null) ?: null,
            'estimatedHours' => $row['EstH'] ?? null,
            'links' => array_values(array_map('strval', $row['Links'] ?? [])),
            ...$extra,
        ];
    }
}
