<?php

namespace App\Mcp\Tools;

use App\Models\MondayConnection;
use App\Models\User;
use App\Services\MondaySnapshotService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Altera campos de um card (inclusive status e nome) numa única alteração no Monday, como o detalhe do card da tela
 * Tarefas. Um campo inválido recusa tudo antes de chamar o Monday.
 */
#[Name('update-task')]
#[Description('Altera campos de um card do Monday (Tarefas, Backlog ou Roadmap): status, nome (chave "name"), prioridade, responsável, sprint, estimativa etc., todos de uma vez. Antes, chame task-options com o item_id para usar campos e opções válidos, mostre à pessoa o que vai mudar e só altere depois que ela confirmar. Valor vazio limpa o campo. Exige a permissão de atualizar cards.')]
#[IsReadOnly(false)]
#[IsDestructive(true)]
class UpdateTaskTool extends TaskTool
{
    protected function run(Request $request, User $user, MondayConnection $connection): array
    {
        $data = $request->validate([
            'item_id' => $this->itemIdRule(),
            'fields' => ['required', 'array', 'min:1', 'max:40'],
        ], [
            'item_id.required' => 'Informe o id do card.',
            'item_id.regex' => 'O id do card deve ter só números.',
            'fields.required' => 'Informe pelo menos um campo a alterar.',
            'fields.array' => 'Informe os campos como um objeto {campo: valor}.',
        ]);
        $changed = $this->monday->changeItemColumns((string) $connection->token, $connection->itemBoards(), $data['item_id'], $data['fields']);
        app(MondaySnapshotService::class)->markStale();
        Log::info('Card alterado pelo MCP.', ['item' => $data['item_id'], 'fields' => $changed, 'user' => $user->email]);

        return ['saved' => true, 'item_id' => $data['item_id'], 'campos' => $changed];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'item_id' => $this->itemIdSchema($schema)->required(),
            'fields' => $this->fieldsSchema($schema)->required(),
        ];
    }
}
