<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BoardCatalog;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Descoberta dos quadros que as consultas leem: nome, quantidade de cards, campos, rótulos de status, grupos de status
 * normalizados, filtros aceitos e a última sincronização.
 */
#[Name('boards')]
#[Description('Quadros do Monday que o MCP consulta (funil = Funil de Demandas, backlog, tarefas): nome, total de cards, campos de cada card, rótulos de status do quadro, como os status viram grupos (pendente, planejado, andamento, concluido, removido; regra dos 12 status oficiais, com os nomes antigos pelo equivalente), quantos clientes distintos e a situação da sincronização. Use antes de board-items, board-summary e client-report.')]
#[IsReadOnly]
class BoardsTool extends BoardQueryTool
{
    /** Campos de cada card nas listagens. */
    public const FIELDS = ['board', 'id', 'name', 'url', 'status', 'statusGroup', 'type', 'client', 'responsible', 'priority', 'sprints', 'createdAt', 'estimatedHours', 'realHours', 'epic', 'group', 'origin', 'module', 'requester', 'links', 'demandId'];

    protected function data(Request $request, User $user): array
    {
        $loaded = $this->catalog()->load($this->connection(), BoardCatalog::BOARDS);
        $this->scanned = count($loaded['items']);
        $boards = [];
        foreach (BoardCatalog::BOARDS as $board) {
            $items = array_filter($loaded['items'], fn (array $item): bool => $item['board'] === $board);
            $boards[] = [
                'board' => $board,
                'name' => $loaded['names'][$board] ?? '',
                'cards' => count($items),
                'statusLabels' => $loaded['statusLabels'][$board] ?? [],
                'statusRule' => BoardCatalog::statusRules()[$board],
                'distinctClients' => count(array_unique(array_filter(array_column($items, 'client')))),
                'withoutClient' => count(array_filter($items, fn (array $item): bool => $item['client'] === '')),
            ];
        }

        return [
            'boards' => $boards,
            'fields' => self::FIELDS,
            'statusGroups' => BoardCatalog::STATUS_GROUPS,
            'relationships' => 'Funil → Backlog → Tarefas não é 1:1. demandId junta os cards ligados pela coluna de relação (Conectar quadros) ou, entre quadros diferentes, pelo mesmo nome (sem "(copy)", maiúsculas e acentos). Contagens de quadros diferentes não devem ser somadas como demandas; use as demandas únicas do client-report.',
            'sprints' => count($loaded['sprints']) > 0 ? ['first' => min(array_column($loaded['sprints'], 'number')), 'last' => max(array_column($loaded['sprints'], 'number'))] : null,
            'sincronizacao' => $loaded['sync'],
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
