<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\MondayConnection;
use App\Models\Task;
use App\Models\User;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Campos que um card aceita e as opções válidas de cada um, para a IA montar create-task e update-task com rótulos,
 * pessoas e sprints que existem no Monday (ou, nas tasks próprias, no Metrics).
 */
#[Name('task-options')]
#[Description('Campos editáveis de um card do Monday e as opções válidas de cada um (rótulos de Status, Tipo, Prioridade e Planejada; pessoas; sprints e épicos ligados), com o formato do valor. Sem item_id, traz os campos do quadro de Tarefas (para create-task); com item_id, os do quadro do card (Tarefas, Backlog ou Roadmap, para update-task). Chame antes de create-task e update-task. Exige a permissão de atualizar cards.')]
#[IsReadOnly]
class TaskOptionsTool extends TaskTool
{
    public function description(): string
    {
        return OwnTasks::enabled()
            ? 'Campos editáveis das tasks do Metrics e as opções válidas de cada um no quadro (rótulos de Status, Tipo, Prioridade e Planejada; pessoas; sprints abertas; épicos), com o formato do valor, e as colunas do quadro (fixas e personalizadas, com tipo e opções; as personalizadas são editadas com a chave "custom:<chave>"). Informe o quadro (funil, backlog ou tarefas; padrão tarefas) para create-task, ou a task (task_id ou item_id) para update-task. Chame antes de create-task e update-task. Exige a permissão de editar tasks em algum quadro.'
            : parent::description();
    }

    protected function ownAction(): TaskAction
    {
        return TaskAction::Edit;
    }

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

    protected function runOwn(Request $request, User $user): array
    {
        $data = $request->validate([
            'task_id' => ['nullable', 'integer', 'min:1'],
            'item_id' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
            'board' => ['nullable', Rule::enum(TaskBoard::class)],
        ], [...OwnTasks::identifierMessages(), 'board.enum' => 'Informe o quadro: funil, backlog ou tarefas.']);
        $task = isset($data['task_id']) || isset($data['item_id']) ? OwnTasks::find($data, $user) : null;
        $board = $task->board ?? TaskBoard::from($data['board'] ?? TaskBoard::Tasks->value);
        OwnTasks::authorize($user, 'viewAny', [Task::class, $board]);

        return [
            'quadro' => ['id' => $board->value, 'nome' => $board->label()],
            ...($task ? ['taskId' => $task->id] : []),
            'campos' => OwnTasks::options($board),
            'colunas' => OwnTasks::columns($board),
            'observacao' => 'Em fields, use o id ou o título do campo como chave. Responsáveis, sprints e épico usam os ids de options. As colunas personalizadas (fixa=false em colunas) entram em fields com a chave "custom:<chave>" (o "campo" da coluna) e o valor no "formato" dela. Para mudar de quadro use move-task.',
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        if (OwnTasks::enabled()) {
            return [
                ...OwnTasks::identifierSchema($schema),
                'board' => $schema->string()->enum(TaskBoard::values())->description('Quadro das tasks: funil, backlog ou tarefas (padrão tarefas). Ignorado quando a task é informada.'),
            ];
        }

        return ['item_id' => $this->itemIdSchema($schema)];
    }
}
