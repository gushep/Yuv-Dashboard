<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Services\TaskService;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Gera em Tarefas a task que vai executar uma demanda do Funil ou do Backlog, como o botão "Gerar task" do detalhe:
 * copia tipo, prioridade, planejada, cliente, textos, épico e estimativa e liga a nova task à demanda.
 */
#[Name('generate-task')]
#[Description('Gera no quadro Tarefas a task que vai executar uma demanda do Funil ou do Backlog do Metrics, ligada a ela (demanda de origem). Copia tipo, prioridade, planejada, cliente, descrição, requisitos, épico e tempo estimado; nome e status podem ser informados. Identifique a demanda por task_id (ou item_id do Monday). Mostre à pessoa a demanda e a task que será gerada e só gere depois que ela confirmar. Exige permissão de criar em Tarefas.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class GenerateTaskTool extends OwnTaskTool
{
    protected function action(): TaskAction
    {
        return TaskAction::Create;
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            ...OwnTasks::identifierRules(),
            'name' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'string', 'max:80'],
        ], [...OwnTasks::identifierMessages(), 'name.max' => 'O nome deve ter no máximo 500 caracteres.']);
        $demand = OwnTasks::find($data, $user);
        OwnTasks::authorize($user, 'create', [Task::class, TaskBoard::Tasks]);
        if (! TaskFieldOption::allows('status', TaskBoard::Tasks, $data['status'] ?? null)) {
            throw ValidationException::withMessages(['status' => "O status \"{$data['status']}\" não existe no quadro Tarefas."]);
        }
        $task = app(TaskService::class)->generate($demand, $user, $data['name'] ?? null, $data['status'] ?? null);
        Log::info('Task gerada pelo MCP.', ['task' => $task->id, 'demand' => $demand->id, 'user' => $user->email]);

        return ['created' => true, ...OwnTasks::summary($task), 'demanda' => app(TaskService::class)->reference($demand)];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...OwnTasks::identifierSchema($schema),
            'name' => $schema->string()->description('Nome da task gerada (padrão: o nome da demanda).'),
            'status' => $schema->string()->description('Status inicial em Tarefas (de task-options).'),
        ];
    }
}
