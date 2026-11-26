<?php

namespace App\Mcp\Tools;

use App\Models\MondayConnection;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Campos que um card aceita e as opções válidas de cada um, para a IA montar create-task e update-task com rótulos,
 * pessoas e sprints que existem no Monday.
 */
#[Name('task-options')]
#[Description('Campos editáveis de um card do Monday e as opções válidas de cada um (rótulos de Status, Tipo, Prioridade e Planejada; pessoas; sprints e épicos ligados), com o formato do valor. Sem item_id, traz os campos do quadro de Tarefas (para create-task); com item_id, os do quadro do card (Tarefas, Backlog ou Roadmap, para update-task). Chame antes de create-task e update-task. Exige a permissão de atualizar cards.')]
#[IsReadOnly]
class TaskOptionsTool extends TaskTool
{
    protected function run(Request $request, User $user, MondayConnection $connection): array
    {
        $data = $request->validate(['item_id' => $this->itemIdRule(false)], ['item_id.regex' => 'O id do card deve ter só números.']);
        $board = isset($data['item_id'])
            ? $this->monday->itemBoard((string) $connection->token, $connection->itemBoards(), $data['item_id'])
            : ['id' => (string) $connection->board_id, 'name' => 'Tarefas', 'columns' => $this->monday->boardColumns((string) $connection->token, (string) $connection->board_id)];

        return [
            'quadro' => ['id' => $board['id'], 'nome' => $board['name']],
            'campos' => array_map(fn (array $column): array => [...$column, 'formato' => self::FORMATS[$column['type']] ?? 'texto'],
                $this->monday->editableColumns((string) $connection->token, $board['columns'])),
            'observacao' => 'Em fields, use o id ou o título do campo como chave. Em update-task, a chave "name" muda o nome do card. Espelhos, fórmulas e arquivos são calculados pelo Monday e não aparecem aqui.',
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['item_id' => $this->itemIdSchema($schema)];
    }
}
