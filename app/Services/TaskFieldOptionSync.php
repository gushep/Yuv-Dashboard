<?php

namespace App\Services;

use App\Models\MondayConnection;
use App\Models\TaskFieldOption;
use App\TaskBoard;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Copia do Monday as opções (rótulo, cor e ordem) das colunas Status, Tipo, Prioridade e Planejada dos quadros Funil, Backlog e
 * Tarefas para task_field_options, por quadro. Só lê do Monday. É idempotente: rodar de novo só atualiza cor e posição;
 * rótulos desativados no Monday ficam de fora, e opções criadas ou arquivadas no Metrics não são mexidas.
 */
class TaskFieldOptionSync
{
    /** Quadro do Monday de cada quadro do Metrics. */
    public const BOARDS = [
        'funil' => '18401224089',
        'backlog' => '18432927592',
        'tarefas' => '18413632359',
    ];

    /** Títulos (normalizados) que identificam a coluna de cada campo e a chave do mapeamento das Configurações. */
    private const COLUMNS = [
        'status' => ['titles' => ['status'], 'map' => 'Status'],
        'type' => ['titles' => ['tipo'], 'map' => 'Tipo'],
        'priority' => ['titles' => ['prioridade', 'priority', 'impacto', 'severidade'], 'map' => 'Prioridade'],
        'planned' => ['titles' => ['planejada', 'planejado'], 'map' => 'Planejada'],
    ];

    /** @var list<string> quadros do Metrics pulados na última sincronização porque o quadro foi excluído no Monday */
    public array $skipped = [];

    public function __construct(private MondayService $monday) {}

    /**
     * @return array<string, array<string, int>> quadro => campo => opções gravadas
     */
    public function sync(MondayConnection $connection): array
    {
        $result = [];
        $this->skipped = [];
        foreach (self::BOARDS as $board => $mondayBoardId) {
            try {
                $columns = $this->monday->boardColumns((string) $connection->token, $mondayBoardId);
            } catch (RuntimeException $exception) {
                if (! $this->deletedOnMonday((string) $connection->token, $mondayBoardId)) {
                    throw $exception;
                }
                // Quadro excluído no Monday: as opções já copiadas continuam valendo no Metrics.
                $this->skipped[] = $board;

                continue;
            }
            $mapped = (string) $connection->board_id === $mondayBoardId ? ($connection->column_map ?? []) : [];
            foreach (self::COLUMNS as $field => $match) {
                $column = $this->column($columns, $match['titles'], $mapped[$match['map']] ?? null);
                $options = $column ? $this->monday->statusOptions($column) : [];
                foreach ($options as $position => $option) {
                    TaskFieldOption::query()->updateOrCreate(
                        ['field' => $field, 'board' => TaskBoard::from($board)->value, 'label' => mb_substr($option['label'], 0, 80)],
                        ['color' => $option['color'], 'position' => $position],
                    );
                }
                $result[$board][$field] = count($options);
            }
        }

        return $result;
    }

    private function deletedOnMonday(string $token, string $boardId): bool
    {
        $data = $this->monday->query($token, 'query ($boards: [ID!]!) { boards(ids: $boards, state: all) { id state } }', ['boards' => [$boardId]]);

        return ($data['boards'][0]['state'] ?? null) === 'deleted';
    }

    /**
     * Coluna do campo: a mapeada nas Configurações (quadro de Tarefas) ou a primeira de rótulos com um dos títulos.
     *
     * @param  list<array{id: string, title: string, type: string, settings_str: string}>  $columns
     * @param  list<string>  $titles
     * @return array{id: string, title: string, type: string, settings_str: string}|null
     */
    private function column(array $columns, array $titles, ?string $mappedId): ?array
    {
        $labeled = array_values(array_filter($columns, fn (array $column): bool => in_array($column['type'] ?? '', ['status', 'dropdown'], true)));
        if (filled($mappedId)) {
            foreach ($labeled as $column) {
                if ((string) $column['id'] === $mappedId) {
                    return $column;
                }
            }
        }
        foreach ($labeled as $column) {
            if (in_array(mb_strtolower(trim((string) preg_replace('/\s+/', ' ', Str::ascii((string) $column['title'])))), $titles, true)) {
                return $column;
            }
        }

        return null;
    }
}
