<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Contagens agrupadas no servidor, sem trazer os cards: por quadro, cliente, status, grupo de status, tipo, sprint,
 * responsável ou mês de criação, com os mesmos filtros da listagem.
 */
#[Name('board-summary')]
#[Description('Conta e agrupa no servidor os cards dos quadros Funil de Demandas, Backlog e Tarefas, por uma ou duas dimensões (board, client, status, status_group, type, sprint, responsible, created_month), com os mesmos filtros de board-items. Devolve por grupo: cards, demandas únicas e horas estimadas e reais. Agrupando por sprint, o card que passou por várias sprints conta em cada uma.')]
#[IsReadOnly]
class BoardSummaryTool extends BoardQueryTool
{
    private const DIMENSIONS = ['board', 'client', 'status', 'status_group', 'type', 'sprint', 'responsible', 'created_month'];

    protected function data(Request $request, User $user): array
    {
        $filters = $this->filters($request);
        $data = $request->validate([
            'group_by' => ['required', 'array', 'min:1', 'max:2'],
            'group_by.*' => [Rule::in(self::DIMENSIONS)],
        ], [
            'group_by.required' => 'Informe group_by com uma ou duas dimensões.',
            'group_by.max' => 'Agrupe por no máximo duas dimensões.',
            'group_by.*.in' => 'Dimensão inválida. Use: '.implode(', ', self::DIMENSIONS).'.',
        ]);
        $dimensions = array_values(array_unique($data['group_by']));
        $loaded = $this->catalog()->loadWithDemands($this->connection(), $filters['boards']);
        $items = $this->applyFilters($loaded['items'], $filters);
        $this->scanned = count($loaded['items']);

        $groups = [];
        foreach ($items as $item) {
            foreach ($this->keys($item, $dimensions) as $values) {
                $key = json_encode($values);
                $groups[$key] ??= ['group' => array_combine($dimensions, $values), 'cards' => 0, 'demands' => [], 'estimatedHours' => 0.0, 'realHours' => 0.0];
                $groups[$key]['cards']++;
                $groups[$key]['demands'][$item['demandId']] = true;
                $groups[$key]['estimatedHours'] += (float) ($item['estimatedHours'] ?? 0);
                $groups[$key]['realHours'] += (float) ($item['realHours'] ?? 0);
            }
        }
        $groups = array_values(array_map(fn (array $group): array => [
            ...$group,
            'demands' => count($group['demands']),
            'estimatedHours' => round($group['estimatedHours'], 1),
            'realHours' => round($group['realHours'], 1),
        ], $groups));
        usort($groups, fn (array $a, array $b): int => [$b['cards'], json_encode($a['group'])] <=> [$a['cards'], json_encode($b['group'])]);
        $this->returned = count($groups);

        return [
            'groupBy' => $dimensions,
            'totalCards' => count($items),
            'totalDemands' => count(array_unique(array_column($items, 'demandId'))),
            'groups' => $groups,
            'sincronizacao' => $loaded['sync'],
        ];
    }

    /**
     * Combinações de valores do card nas dimensões pedidas (a sprint pode ter vários valores).
     *
     * @param  array<string, mixed>  $item
     * @param  list<string>  $dimensions
     * @return list<list<string|int|null>>
     */
    private function keys(array $item, array $dimensions): array
    {
        $combinations = [[]];
        foreach ($dimensions as $dimension) {
            $values = match ($dimension) {
                'board' => [$item['board']],
                'client' => [self::clientLabel($item['client'])],
                'status' => [$item['status'] === '' ? '(sem status)' : $item['status']],
                'status_group' => [$item['statusGroup']],
                'type' => [$item['type'] === '' ? '(sem tipo)' : $item['type']],
                'sprint' => $item['sprints'] === [] ? [null] : $item['sprints'],
                'responsible' => [$item['responsible'] === '' ? '(sem responsável)' : $item['responsible']],
                'created_month' => [$item['createdAt'] === null ? null : substr((string) $item['createdAt'], 0, 7)],
            };
            $combinations = array_merge(...array_map(fn (array $combination): array => array_map(fn (mixed $value): array => [...$combination, $value], $values), $combinations));
        }

        return $combinations;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_by' => $schema->array()->items($schema->string()->enum(self::DIMENSIONS))->description('Uma ou duas dimensões de agrupamento.')->required(),
            ...$this->filterSchema($schema),
        ];
    }
}
