<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BoardCatalog;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Listagem completa dos quadros, paginada por cursor. As páginas seguintes usam o mesmo dado da primeira; se o dado
 * mudou entre uma página e outra, a listagem precisa recomeçar, para não pular nem repetir cards.
 */
#[Name('board-items')]
#[Description('Lista os cards dos quadros Funil de Demandas, Backlog e Tarefas, com cliente, status como está no card e grupo de status (pendente, planejado, andamento, concluido, removido), tipo, responsável, prioridade, sprints, data de criação, horas, vínculos e demandId (a demanda a que o card pertence). Filtros por quadro, cliente, status, grupo de status, tipo, responsável, sprint, data de criação e nome. Paginada: page_size padrão 200, máximo 500; enquanto houver next_cursor, chame de novo com cursor para buscar a próxima página. Para contagens, prefira board-summary ou client-report, que agrupam no servidor.')]
#[IsReadOnly]
class BoardItemsTool extends BoardQueryTool
{
    private const DEFAULT_PAGE = 200;

    private const MAX_PAGE = 500;

    protected function data(Request $request, User $user): array
    {
        $filters = $this->filters($request);
        $paging = $request->validate([
            'page_size' => ['nullable', 'integer', 'between:1,'.self::MAX_PAGE],
            'cursor' => ['nullable', 'string', 'max:500'],
            'fields' => ['nullable', 'array'],
            'fields.*' => [Rule::in(BoardsTool::FIELDS)],
        ], [
            'page_size.between' => 'page_size vai de 1 a '.self::MAX_PAGE.'.',
            'fields.*.in' => 'Campo inválido. Campos aceitos: '.implode(', ', BoardsTool::FIELDS).'.',
        ]);
        $pageSize = (int) ($paging['page_size'] ?? self::DEFAULT_PAGE);
        $cursor = isset($paging['cursor']) ? $this->decodeCursor($paging['cursor']) : null;

        $loaded = $this->catalog()->loadWithDemands($this->connection(), $filters['boards'], refresh: $cursor === null);
        $key = sha1($loaded['version'].json_encode($filters));
        if ($cursor !== null && $cursor['k'] !== $key) {
            throw new RuntimeException('Os dados mudaram desde a página anterior (atualização do Monday ou outros filtros). Recomece a listagem sem cursor.');
        }

        $order = array_flip(BoardCatalog::BOARDS);
        $items = $this->applyFilters($loaded['items'], $filters);
        usort($items, fn (array $a, array $b): int => [$order[$a['board']], (int) $a['id']] <=> [$order[$b['board']], (int) $b['id']]);
        $this->scanned = count($loaded['items']);
        $offset = $cursor['o'] ?? 0;
        $page = array_slice($items, $offset, $pageSize);
        $this->returned = count($page);
        $next = $offset + $pageSize < count($items) ? $this->encodeCursor(['k' => $key, 'o' => $offset + $pageSize]) : null;
        $fields = $paging['fields'] ?? null;

        return [
            'total' => count($items),
            'offset' => $offset,
            'pageSize' => $pageSize,
            'returned' => count($page),
            'nextCursor' => $next,
            'items' => $fields === null ? $page : array_map(fn (array $item): array => array_intersect_key($item, array_flip([...$fields, 'board', 'id'])), $page),
            'sincronizacao' => $loaded['sync'],
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->filterSchema($schema),
            'page_size' => $schema->integer()->min(1)->max(self::MAX_PAGE)->description('Cards por página (padrão '.self::DEFAULT_PAGE.', máximo '.self::MAX_PAGE.').'),
            'cursor' => $schema->string()->description('next_cursor da página anterior, com os mesmos filtros.'),
            'fields' => $schema->array()->items($schema->string()->enum(BoardsTool::FIELDS))->description('Só estes campos em cada card (board e id sempre vêm). Sem informar, todos.'),
        ];
    }

    /**
     * @param  array{k: string, o: int}  $cursor
     */
    private function encodeCursor(array $cursor): string
    {
        return rtrim(strtr(base64_encode(json_encode($cursor)), '+/', '-_'), '=');
    }

    /**
     * @return array{k: string, o: int}
     */
    private function decodeCursor(string $cursor): array
    {
        $data = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
        if (! is_array($data) || ! is_string($data['k'] ?? null) || ! is_int($data['o'] ?? null) || $data['o'] < 0) {
            throw new RuntimeException('Cursor inválido. Recomece a listagem sem cursor.');
        }

        return ['k' => $data['k'], 'o' => $data['o']];
    }
}
