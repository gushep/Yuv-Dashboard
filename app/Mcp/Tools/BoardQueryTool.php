<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BoardCatalog;
use App\Screen;
use App\Support\SprintRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Consultas dos quadros Funil de Demandas, Backlog e Tarefas. Liberadas para quem tem a tela Tarefas, a mesma que mostra
 * as abas Roadmap e Backlog no Metrics. Somente leitura; toda resposta traz a situação da sincronização de cada quadro.
 */
abstract class BoardQueryTool extends ScreenTool
{
    /** Valor do filtro de cliente que pega os cards sem cliente informado. */
    public const NO_CLIENT = 'Sem cliente informado';

    /** Quantos cards a última resposta leu e devolveu, para o log de volume. */
    protected int $scanned = 0;

    protected int $returned = 0;

    protected function screen(): Screen
    {
        return Screen::RawData;
    }

    public function handle(Request $request): Response
    {
        $startedAt = microtime(true);
        $this->scanned = $this->returned = 0;
        $response = parent::handle($request);
        Log::info('Consulta MCP dos quadros.', [
            'tool' => $this->name(),
            'user' => $request->user()?->getAuthIdentifier(),
            'scanned' => $this->scanned,
            'returned' => $this->returned,
            'ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'error' => $response->isError(),
        ]);

        return $response;
    }

    protected function catalog(): BoardCatalog
    {
        return app(BoardCatalog::class);
    }

    /**
     * Filtros comuns validados.
     *
     * @return array{boards: list<string>, client: ?string, status: ?string, status_group: ?string, type: ?string, responsible: ?string, sprint_from: ?int, sprint_to: ?int, created_from: ?string, created_to: ?string, search: ?string}
     */
    protected function filters(Request $request): array
    {
        $data = $request->validate([
            'boards' => ['nullable', 'array'],
            'boards.*' => [Rule::in(BoardCatalog::BOARDS)],
            'client' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'max:100'],
            'status_group' => ['nullable', Rule::in(BoardCatalog::STATUS_GROUPS)],
            'type' => ['nullable', 'string', 'max:100'],
            'responsible' => ['nullable', 'string', 'max:150'],
            'sprint_from' => ['nullable', 'integer', 'between:1,999999'],
            'sprint_to' => ['nullable', 'integer', 'between:1,999999'],
            'created_from' => ['nullable', 'date_format:Y-m-d'],
            'created_to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:150'],
        ], [
            'boards.*.in' => 'Quadro inválido: use funil, backlog ou tarefas.',
            'status_group.in' => 'Grupo de status inválido: use '.implode(', ', BoardCatalog::STATUS_GROUPS).'.',
            'created_from.date_format' => 'Use a data no formato AAAA-MM-DD.',
            'created_to.date_format' => 'Use a data no formato AAAA-MM-DD.',
        ]);
        $boards = array_values(array_intersect(BoardCatalog::BOARDS, $data['boards'] ?? BoardCatalog::BOARDS));

        return [
            'boards' => $boards === [] ? BoardCatalog::BOARDS : $boards,
            ...array_map(fn (mixed $value): mixed => $value === '' ? null : $value, [
                'client' => $data['client'] ?? null,
                'status' => $data['status'] ?? null,
                'status_group' => $data['status_group'] ?? null,
                'type' => $data['type'] ?? null,
                'responsible' => $data['responsible'] ?? null,
                'sprint_from' => isset($data['sprint_from']) ? (int) $data['sprint_from'] : null,
                'sprint_to' => isset($data['sprint_to']) ? (int) $data['sprint_to'] : null,
                'created_from' => $data['created_from'] ?? null,
                'created_to' => $data['created_to'] ?? null,
                'search' => $data['search'] ?? null,
            ]),
        ];
    }

    /**
     * Aplica os filtros. Sprint vale só para o Tarefas (Funil e Backlog não têm sprint): um card entra se passou por
     * alguma sprint do intervalo. Texto compara sem diferenciar maiúsculas e acentos.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    protected function applyFilters(array $items, array $filters): array
    {
        $contains = fn (?string $value, ?string $filter): bool => $filter === null || str_contains(SprintRules::normalize($value), SprintRules::normalize($filter));
        $noClient = $filters['client'] !== null && SprintRules::normalize($filters['client']) === SprintRules::normalize(self::NO_CLIENT);

        return array_values(array_filter($items, function (array $item) use ($filters, $contains, $noClient): bool {
            $created = $item['createdAt'] === null ? null : substr((string) $item['createdAt'], 0, 10);
            $sprintFilter = $filters['sprint_from'] !== null || $filters['sprint_to'] !== null;

            return ($noClient ? $item['client'] === '' : $contains($item['client'], $filters['client']))
                && $contains($item['status'], $filters['status'])
                && ($filters['status_group'] === null || $item['statusGroup'] === $filters['status_group'])
                && $contains($item['type'], $filters['type'])
                && $contains($item['responsible'], $filters['responsible'])
                && $contains($item['name'], $filters['search'])
                && (! $sprintFilter || ($item['board'] === BoardCatalog::TASKS && array_filter($item['sprints'], fn (int $sprint): bool => $sprint >= ($filters['sprint_from'] ?? 0) && $sprint <= ($filters['sprint_to'] ?? PHP_INT_MAX)) !== []))
                && ($filters['created_from'] === null || ($created !== null && $created >= $filters['created_from']))
                && ($filters['created_to'] === null || ($created !== null && $created <= $filters['created_to']));
        }));
    }

    /**
     * Esquema dos filtros comuns.
     *
     * @return array<string, Type>
     */
    protected function filterSchema(JsonSchema $schema): array
    {
        return [
            'boards' => $schema->array()->items($schema->string()->enum(BoardCatalog::BOARDS))->description('Quadros consultados: funil (Funil de Demandas), backlog e tarefas. Sem informar, os três.'),
            'client' => $schema->string()->description('Parte do nome do cliente. Use "'.self::NO_CLIENT.'" para os cards sem cliente.'),
            'status' => $schema->string()->description('Parte do status como está no card (ex.: "qa", "novo", "concluído").'),
            'status_group' => $schema->string()->enum(BoardCatalog::STATUS_GROUPS)->description('Grupo de status normalizado: pendente (Novo, Em análise, Aguardando informações), planejado (Roadmap, Priorizado, Backlog, A fazer), andamento (Em andamento, Em QA, Bloqueado), concluido (Concluído) ou removido (Cancelado). Nomes antigos valem pelo status oficial equivalente.'),
            'type' => $schema->string()->description('Parte do tipo (ex.: "suporte", "melhoria", "bug").'),
            'responsible' => $schema->string()->description('Parte do nome do responsável.'),
            'sprint_from' => $schema->integer()->min(1)->description('Só Tarefas: cards que passaram por esta sprint ou posterior. Exclui Funil e Backlog, que não têm sprint.'),
            'sprint_to' => $schema->integer()->min(1)->description('Só Tarefas: cards que passaram por esta sprint ou anterior.'),
            'created_from' => $schema->string()->description('Criados a partir desta data (AAAA-MM-DD).'),
            'created_to' => $schema->string()->description('Criados até esta data (AAAA-MM-DD).'),
            'search' => $schema->string()->description('Parte do nome do card.'),
        ];
    }

    /**
     * Cliente para agrupar: o nome como está no Monday, ou o grupo dos cards sem cliente.
     */
    protected static function clientLabel(string $client): string
    {
        return $client === '' ? self::NO_CLIENT : $client;
    }
}
