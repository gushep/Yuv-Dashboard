<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\MondayConnection;
use App\Models\User;
use App\Services\MondaySnapshotService;
use App\Services\TaskService;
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
 * Arquiva um card no Monday em vez de apagá-lo: some dos quadros e das métricas, mas pode ser restaurado pelo arquivo
 * do quadro. Nas tasks próprias, arquiva a task (histórico "Arquivada" assinado pela pessoa do token).
 */
#[Name('archive-task')]
#[Description('Arquiva um card do Monday (Tarefas, Backlog ou Roadmap). O card some do quadro e das métricas, mas pode ser restaurado no Monday pelo arquivo do quadro; não há exclusão definitiva pelo MCP. Mostre à pessoa o nome e o link do card e só arquive depois que ela confirmar. Exige a permissão de atualizar cards.')]
#[IsReadOnly(false)]
#[IsDestructive(true)]
class ArchiveTaskTool extends TaskTool
{
    public function description(): string
    {
        return OwnTasks::enabled()
            ? 'Arquiva uma task do Metrics (Funil, Backlog ou Tarefas). A task some do quadro e das métricas, mas pode ser desarquivada no Metrics; não há exclusão definitiva pelo MCP. Identifique a task por task_id (ou item_id do Monday). Mostre à pessoa o nome e o link da task e só arquive depois que ela confirmar. Exige a permissão de arquivar no quadro.'
            : parent::description();
    }

    protected function ownAction(): TaskAction
    {
        return TaskAction::Archive;
    }

    protected function run(Request $request, User $user, MondayConnection $connection): array
    {
        $data = $request->validate(['item_id' => $this->itemIdRule()], [
            'item_id.required' => 'Informe o id do card.',
            'item_id.regex' => 'O id do card deve ter só números.',
        ]);
        $archived = $this->monday->archiveItem((string) $connection->token, $connection->itemBoards(), $data['item_id']);
        app(MondaySnapshotService::class)->markStale();
        Log::info('Card arquivado pelo MCP.', ['item' => $archived['id'], 'name' => $archived['name'], 'user' => $user->email]);

        return ['archived' => true, ...$archived, 'restaurar' => 'No Monday, abra o arquivo do quadro e restaure o card.'];
    }

    protected function runOwn(Request $request, User $user): array
    {
        $data = $request->validate(OwnTasks::identifierRules(), OwnTasks::identifierMessages());
        $task = OwnTasks::find($data, $user, 'archive');
        app(TaskService::class)->archive($task);
        Log::info('Task arquivada pelo MCP.', ['task' => $task->id, 'name' => $task->name, 'user' => $user->email]);

        return ['archived' => true, ...OwnTasks::summary($task), 'restaurar' => 'No Metrics, filtre as tasks arquivadas do quadro e desarquive a task.'];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->identifierSchema($schema);
    }
}
