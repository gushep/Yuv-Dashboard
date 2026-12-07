<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\MondayConnection;
use App\Models\User;
use App\Services\TaskCommentService;
use App\TaskAction;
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
 * Nas tasks próprias, o comentário é da pessoa do token, entra no histórico e avisa os envolvidos (TaskCommentService).
 */
#[Name('comment-task')]
#[Description('Publica um comentário em um card do Monday (Tarefas, Backlog ou Roadmap), assinado com o nome da pessoa conectada. Mostre o texto à pessoa e só publique depois que ela confirmar. Não anexa arquivos. Exige a permissão de atualizar cards.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class CommentTaskTool extends TaskTool
{
    public function description(): string
    {
        return OwnTasks::enabled()
            ? 'Publica um comentário em uma task do Metrics (Funil, Backlog ou Tarefas) em nome da pessoa conectada; os envolvidos e as pessoas marcadas com @[Nome](user:ID) são avisados. Identifique a task por task_id (ou item_id do Monday). Mostre o texto à pessoa e só publique depois que ela confirmar. Não anexa arquivos. Exige a permissão de comentar no quadro.'
            : parent::description();
    }

    protected function ownAction(): TaskAction
    {
        return TaskAction::Comment;
    }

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

    protected function runOwn(Request $request, User $user): array
    {
        $data = $request->validate([
            ...OwnTasks::identifierRules(),
            'text' => ['required', 'string', 'max:20000'],
        ], [
            ...OwnTasks::identifierMessages(),
            'text.required' => 'Escreva o comentário.',
            'text.max' => 'O comentário deve ter no máximo 20.000 caracteres.',
        ]);
        $task = OwnTasks::find($data, $user, 'comment');
        $comment = app(TaskCommentService::class)->create($task, $user, $data['text']);
        Log::info('Comentário publicado pelo MCP.', ['task' => $task->id, 'comment' => $comment->id, 'user' => $user->email]);

        return ['saved' => true, ...OwnTasks::summary($task), 'commentId' => $comment->id];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->identifierSchema($schema),
            'text' => $schema->string()->description('Texto do comentário (até 20.000 caracteres).')->required(),
        ];
    }
}
