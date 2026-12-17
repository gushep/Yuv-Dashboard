<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BoardCatalog;
use App\Models\User;
use App\Support\SprintRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Relatório consolidado por cliente desde uma sprint: demandas do Funil e do Backlog do período, tarefas e suporte por
 * grupo de status, totais por quadro e demandas únicas (cards ligados contam uma vez).
 */
#[Name('client-report')]
#[Description('Relatório por cliente desde uma sprint (padrão: 16): para cada cliente, demandas do Funil de Demandas e do Backlog, tarefas (sem suporte) e suporte do quadro Tarefas por grupo de status (pendente, planejado, andamento, concluido, removido; regra dos 12 status oficiais), totais por quadro e demandas únicas. Tarefas entram se passaram pela sprint informada ou posterior (sem sprint, se criadas a partir do início dela); Funil e Backlog entram se criados a partir do início da sprint ou ligados a uma tarefa do período. Card sem cliente herda o cliente de outro card da mesma demanda. Status de hoje (fotografia atual).')]
#[IsReadOnly]
class ClientReportTool extends BoardQueryTool
{
    private const DEFAULT_SPRINT = 16;

    protected function data(Request $request, User $user): array
    {
        $data = $request->validate([
            'since_sprint' => ['nullable', 'integer', 'between:1,999999'],
            'client' => ['nullable', 'string', 'max:150'],
            'include_without_client' => ['nullable', 'boolean'],
        ]);
        $since = (int) ($data['since_sprint'] ?? self::DEFAULT_SPRINT);
        $loaded = $this->catalog()->loadWithDemands($this->connection(), BoardCatalog::BOARDS);
        $this->scanned = count($loaded['items']);
        $start = collect($loaded['sprints'])->firstWhere('number', $since)['start'] ?? null;
        if ($start === null) {
            throw new RuntimeException("A Sprint {$since} não está no quadro de sprints do Monday.");
        }

        $createdSince = fn (array $item): bool => $item['createdAt'] !== null && substr((string) $item['createdAt'], 0, 10) >= $start;
        $tasks = array_filter($loaded['items'], fn (array $item): bool => $item['board'] === BoardCatalog::TASKS
            && ($item['sprints'] === [] ? $createdSince($item) : max($item['sprints']) >= $since));
        $periodDemands = array_flip(array_column($tasks, 'demandId'));
        $demandsItems = array_filter($loaded['items'], fn (array $item): bool => $item['board'] !== BoardCatalog::TASKS
            && ($createdSince($item) || isset($periodDemands[$item['demandId']])));
        $items = [...array_values($demandsItems), ...array_values($tasks)];

        $demandClient = [];
        foreach ($items as $item) {
            if ($item['client'] !== '') {
                $demandClient[$item['demandId']] ??= $item['client'];
            }
        }

        $clients = [];
        foreach ($items as $item) {
            $inherited = $item['client'] === '' && isset($demandClient[$item['demandId']]);
            $client = self::clientLabel($item['client'] !== '' ? $item['client'] : ($demandClient[$item['demandId']] ?? ''));
            $clients[$client] ??= $this->emptyClient($client);
            $section = match (true) {
                $item['board'] === BoardCatalog::FUNNEL => 'funil',
                $item['board'] === BoardCatalog::BACKLOG => 'backlog',
                SprintRules::normalize($item['type']) === 'suporte' => 'suporte',
                default => 'tarefas',
            };
            $clients[$client][$section][$item['statusGroup']]++;
            $clients[$client][$section]['total']++;
            if ($section === 'funil' || $section === 'backlog') {
                $clients[$client][$section]['porStatus'][$item['status'] ?: '(sem status)'] = ($clients[$client][$section]['porStatus'][$item['status'] ?: '(sem status)'] ?? 0) + 1;
            }
            $clients[$client]['demandIds'][$item['demandId']] = true;
            $clients[$client]['clienteHerdado'] += $inherited ? 1 : 0;
        }

        $clientFilter = $data['client'] ?? null;
        $withoutClient = (bool) ($data['include_without_client'] ?? true);
        $rows = array_values(array_filter(array_map(fn (array $row): array => $this->finish($row), $clients), fn (array $row): bool => ($withoutClient || $row['cliente'] !== self::NO_CLIENT)
            && (blank($clientFilter) || str_contains(SprintRules::normalize($row['cliente']), SprintRules::normalize($clientFilter)))));
        usort($rows, fn (array $a, array $b): int => [$a['cliente'] === self::NO_CLIENT, -$a['demandasUnicas'], $a['cliente']] <=> [$b['cliente'] === self::NO_CLIENT, -$b['demandasUnicas'], $b['cliente']]);
        $this->returned = count($rows);

        return [
            'desdeSprint' => $since,
            'inicioDaSprint' => $start,
            'criterio' => "Tarefas: passaram pela Sprint {$since} ou posterior; sem sprint, criadas a partir de {$start}. Funil e Backlog: criados a partir de {$start} ou ligados a uma tarefa do período. Status de hoje.",
            'regrasDeStatus' => BoardCatalog::statusRules(),
            'clientes' => $rows,
            'totais' => [
                'clientes' => count($rows),
                'funil' => array_sum(array_map(fn (array $row): int => $row['funil']['total'], $rows)),
                'backlog' => array_sum(array_map(fn (array $row): int => $row['backlog']['total'], $rows)),
                'tarefas' => array_sum(array_map(fn (array $row): int => $row['tarefas']['total'], $rows)),
                'suporte' => array_sum(array_map(fn (array $row): int => $row['suporte']['total'], $rows)),
                'demandasUnicas' => array_sum(array_column($rows, 'demandasUnicas')),
            ],
            'observacao' => 'Os totais de quadros não são somados como demandas: um card que passou do Funil para o Backlog e para o Tarefas é uma demanda só (demandasUnicas). Nos totais, cada demanda conta uma vez por cliente.',
            'sincronizacao' => $loaded['sync'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyClient(string $client): array
    {
        $groups = [...array_fill_keys(BoardCatalog::STATUS_GROUPS, 0), 'total' => 0];

        return [
            'cliente' => $client,
            'funil' => [...$groups, 'porStatus' => []],
            'backlog' => [...$groups, 'porStatus' => []],
            'tarefas' => $groups,
            'suporte' => $groups,
            'demandIds' => [],
            'clienteHerdado' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function finish(array $row): array
    {
        $demands = count($row['demandIds']);
        unset($row['demandIds']);
        foreach (['funil', 'backlog'] as $section) {
            $row[$section]['porStatus'] = (object) $row[$section]['porStatus'];
        }

        return [
            ...$row,
            'totaisPorQuadro' => ['funil' => $row['funil']['total'], 'backlog' => $row['backlog']['total'], 'tarefas' => $row['tarefas']['total'] + $row['suporte']['total']],
            'demandasUnicas' => $demands,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'since_sprint' => $schema->integer()->min(1)->description('Sprint inicial do período (padrão 16).'),
            'client' => $schema->string()->description('Parte do nome do cliente, para ver um cliente só.'),
            'include_without_client' => $schema->boolean()->description('Inclui o grupo "'.self::NO_CLIENT.'" (padrão: sim).'),
        ];
    }
}
