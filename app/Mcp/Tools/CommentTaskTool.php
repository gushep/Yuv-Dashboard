<?php

namespace App\Mcp\Tools;

use App\Models\MondayConnection;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Comenta no card do Monday, assinado com o nome da pessoa conectada (o Monday registra o dono do token como autor).
 */
#[Name('comment-task')]
#[Description('Publica um comentário em um card do Monday (Tarefas, Backlog ou Roadmap), assinado com o nome da pessoa conectada. Mostre o texto à pessoa e só publique depois que ela confirmar. Não anexa arquivos. Exige a permissão de atualizar cards.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class CommentTaskTool extends TaskTool
{
    protected function run(Request $request, User $user, MondayConnection $connection): array
    {
        $data = $request->validate([
            'item_id' => $this->itemIdRule(),
            'text' => ['required', 'string', 'max:20000'],
        ], [
            'item_id.required' => 'Informe o id do card.',
            'item_id.regex' => 'O id do card deve ter só números.',
            'text.required' => 'Escreva o comentário.',
            'text.max' => 'O comentário deve ter no máximo 20.000 caracteres.',
        ]);
        $updateId = $this->monday->postComment((string) $connection->token, array_keys($connection->itemBoards()), $data['item_id'], trim($data['text']), $user->name);
        Log::info('Comentário publicado pelo MCP.', ['item' => $data['item_id'], 'update' => $updateId, 'user' => $user->email]);

        return ['saved' => true, 'item_id' => $data['item_id'], 'updateId' => $updateId];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'item_id' => $this->itemIdSchema($schema)->required(),
            'text' => $schema->string()->description('Texto do comentário (até 20.000 caracteres).')->required(),
        ];
    }
}
