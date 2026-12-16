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
 * Leva uma demanda do Funil ou do Backlog para a execução (Tarefas), como o botão "Gerar task" do detalhe: a própria
 * task muda de etapa, sem cópia e sem sprint (TaskService::generate).
 */
#[Name('generate-task')]
#[Description('Leva uma demanda do Funil ou do Backlog do Metrics para a execução, sem sprint. Não cria cópia: a própria task muda de etapa e mantém tudo o que já tem; nome e status podem ser informados. Identifique a demanda por task_id (ou item_id do Monday). Mostre à pessoa a demanda e o que vai mudar e só faça depois que ela confirmar. Exige a permissão de criar tasks.')]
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
            throw ValidationException::withMessages(['status' => "O status \"{$data['status']}\" não é uma opção válida."]);
        }
        $task = app(TaskService::class)->generate($demand, $user, $data['name'] ?? null, $data['status'] ?? null);
        Log::info('Demanda levada para a execução pelo MCP.', ['task' => $task->id, 'user' => $user->email]);

        return ['moved' => true, ...OwnTasks::summary($task->refresh())];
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
