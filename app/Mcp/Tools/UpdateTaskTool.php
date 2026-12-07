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
 * Altera campos de um card (inclusive status e nome) numa única alteração no Monday, como o detalhe do card da tela
 * Tarefas. Um campo inválido recusa tudo antes de chamar o Monday. Nas tasks próprias, grava na task com as regras da
 * API e cada campo alterado entra no histórico assinado pela pessoa do token.
 */
#[Name('update-task')]
#[Description('Altera campos de um card do Monday (Tarefas, Backlog ou Roadmap): status, nome (chave "name"), prioridade, responsável, sprint, estimativa etc., todos de uma vez. Antes, chame task-options com o item_id para usar campos e opções válidos, mostre à pessoa o que vai mudar e só altere depois que ela confirmar. Valor vazio limpa o campo. Exige a permissão de atualizar cards.')]
#[IsReadOnly(false)]
#[IsDestructive(true)]
class UpdateTaskTool extends TaskTool
{
    public function description(): string
    {
        return OwnTasks::enabled()
            ? 'Altera campos de uma task do Metrics (Funil, Backlog ou Tarefas): status, nome (chave "name"), prioridade, responsáveis, sprints, tempo estimado, colunas personalizadas (chave "custom:<chave>") etc., todos de uma vez; cada mudança fica no histórico da task. Identifique a task por task_id (ou item_id do Monday). Antes, chame task-options com a task para usar campos e opções válidos, mostre à pessoa o que vai mudar e só altere depois que ela confirmar. Valor vazio limpa o campo. Para trocar de quadro use move-task. Exige a permissão de editar tasks no quadro.'
            : parent::description();
    }

    protected function ownAction(): TaskAction
    {
        return TaskAction::Edit;
    }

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

    protected function runOwn(Request $request, User $user): array
    {
        $data = $request->validate([
            ...OwnTasks::identifierRules(),
            'fields' => ['required', 'array', 'min:1', 'max:40'],
        ], [
            ...OwnTasks::identifierMessages(),
            'fields.required' => 'Informe pelo menos um campo a alterar.',
            'fields.array' => 'Informe os campos como um objeto {campo: valor}.',
        ]);
        $task = OwnTasks::find($data, $user, 'update');
        $fields = OwnTasks::fields($data['fields']);
        $service = app(TaskService::class);
        $service->update($task, $service->validate($fields, $task), $user);
        Log::info('Task alterada pelo MCP.', ['task' => $task->id, 'fields' => array_keys($fields), 'user' => $user->email]);

        return [
            'saved' => true,
            ...OwnTasks::summary($task),
            'campos' => OwnTasks::fieldTitles($fields, $task->board),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->identifierSchema($schema),
            'fields' => $this->fieldsSchema($schema)->required(),
        ];
    }
}
