<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\MondayConnection;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Services\MondaySnapshotService;
use App\Services\SupportTicketService;
use App\Services\TaskService;
use App\Support\SprintRules;
use App\Support\TaskStatuses;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Cria um card no quadro de Tarefas com os campos informados; sem eles, entra na sprint ativa, em "A fazer" e como não
 * planejado. Como o Monday registra o dono do token como criador, um comentário no card identifica quem criou pelo MCP.
 * Nas tasks próprias, cria a task no quadro pedido com a pessoa do token como autora (histórico "created").
 */
#[Name('create-task')]
#[Description('Cria um card no quadro de Tarefas do Monday com o nome e os campos informados (Status, Tipo, Prioridade, Sprint, Responsável, estimativa etc.). Sem informar, o card entra na sprint ativa, com Status Backlog e Planejada "Não Planejado"; campos enviados prevalecem. Antes, chame task-options para usar campos e opções válidos, mostre à pessoa o card que será criado e só crie depois que ela confirmar. Devolve o id e o link do card. Exige a permissão de atualizar cards.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class CreateTaskTool extends TaskTool
{
    /**
     * Status padrão do card criado no quadro do Monday (caminho legado, só com METRICS_TASKS_SOURCE=monday): o rótulo
     * que existe lá. As tasks do Metrics usam os 12 status oficiais (TaskStatuses).
     */
    private const MONDAY_STATUS = 'Backlog';

    public function description(): string
    {
        return OwnTasks::enabled()
            ? 'Cria uma task no Metrics, no quadro informado (funil, backlog ou tarefas; padrão tarefas), com o nome e os campos (Status, Tipo, Prioridade, Sprints, Responsáveis, Tempo estimado, colunas personalizadas com a chave "custom:<chave>" etc.). Em Tarefas, sem informar, entra na sprint atual, com Status "A fazer" e Planejada "Não Planejado" (quando essas opções existem); campos enviados prevalecem. Um card ligado a uma sprint só aceita os status operacionais (A fazer, Em andamento, Em QA, Bloqueado, Concluído, Cancelado). O pedido e os requisitos vão sempre no campo Descrição (description), nunca em comentário: comentários ficam só para a conversa sobre a task. Antes, chame task-options com o quadro, mostre à pessoa a task que será criada e só crie depois que ela confirmar. Devolve o taskId e o link. Exige a permissão de criar tasks.'
            : parent::description();
    }

    protected function ownAction(): TaskAction
    {
        return TaskAction::Create;
    }

    protected function run(Request $request, User $user, MondayConnection $connection): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'fields' => ['nullable', 'array', 'max:40'],
        ], [
            'name.required' => 'Informe o nome do card.',
            'name.max' => 'O nome deve ter no máximo 255 caracteres.',
            'fields.array' => 'Informe os campos como um objeto {campo: valor}.',
        ]);
        $created = $this->monday->createItem((string) $connection->token, (string) $connection->board_id, $data['name'], $data['fields'] ?? [], $this->defaults($connection));
        app(MondaySnapshotService::class)->markStale();
        try {
            $this->monday->postComment((string) $connection->token, [(string) $connection->board_id], $created['id'], 'Card criado pelo MCP do Yuv Sprint Metrics.', $user->name);
        } catch (RuntimeException $exception) {
            report($exception);
        }
        Log::info('Card criado pelo MCP.', ['item' => $created['id'], 'user' => $user->email]);

        return ['created' => true, 'quadro' => 'Tarefas', ...$created];
    }

    protected function runOwn(Request $request, User $user): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:500'],
            'board' => ['nullable', Rule::enum(TaskBoard::class)],
            'fields' => ['nullable', 'array', 'max:40'],
        ], [
            'name.required' => 'Informe o nome da task.',
            'name.max' => 'O nome deve ter no máximo 500 caracteres.',
            'board.enum' => 'Informe o quadro: funil, backlog ou tarefas.',
            'fields.array' => 'Informe os campos como um objeto {campo: valor}.',
        ]);
        $board = TaskBoard::from($data['board'] ?? TaskBoard::Tasks->value);
        OwnTasks::authorize($user, 'create', [Task::class, $board]);
        $fields = OwnTasks::fields($data['fields'] ?? []);
        $defaults = array_diff_key($this->ownDefaults($board), $fields);
        $service = app(TaskService::class);
        $validated = $service->validate([...$defaults, ...$fields, 'name' => $data['name'], 'board' => $board->value]);
        $task = $service->create($validated, $user);
        Log::info('Task criada pelo MCP.', ['task' => $task->id, 'user' => $user->email]);

        return ['created' => true, ...OwnTasks::summary($task), 'defaults' => array_map(fn (string $key): string => OwnTasks::FIELDS[$key][0], array_keys($defaults))];
    }

    /**
     * Padrões do card no Monday quando os campos não vierem: a sprint ativa, Status Backlog e Planejada "Não Planejado" (as
     * colunas mapeadas nas Configurações), como o Novo Ticket.
     *
     * @return array<string, mixed>
     */
    private function defaults(MondayConnection $connection): array
    {
        $map = $connection->column_map ?? [];

        return array_filter([
            $map['Status'] ?? '' => self::MONDAY_STATUS,
            $map['Sprint'] ?? '' => fn (): array => [app(SupportTicketService::class)->currentSprint($connection)['itemId']],
            $map['Planejada'] ?? '' => fn (array $column): string => collect($this->monday->statusOptions($column))->pluck('label')
                ->first(fn (string $label): bool => str_starts_with(SprintRules::normalize($label), 'nao planejad')) ?? SupportTicketService::UNPLANNED,
        ], fn (mixed $value, string $column): bool => $column !== '', ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Padrões da task própria em Tarefas: a sprint atual, Status "A fazer" (o status de entrada de um card na sprint) e
     * Planejada "Não Planejado", cada um só quando existe (sprint aberta hoje, opção cadastrada no quadro ou campo sem
     * opções).
     *
     * @return array<string, mixed>
     */
    private function ownDefaults(TaskBoard $board): array
    {
        if ($board !== TaskBoard::Tasks) {
            return [];
        }
        $unplanned = collect(TaskFieldOption::labels('planned', $board))->pluck('label')
            ->first(fn (string $label): bool => str_starts_with(SprintRules::normalize($label), 'nao planejad')) ?? SupportTicketService::UNPLANNED;
        $sprint = Sprint::current();

        return array_filter([
            'status' => TaskFieldOption::allows('status', $board, TaskStatuses::TO_DO) ? TaskStatuses::TO_DO : null,
            'sprints' => $sprint ? [$sprint->id] : null,
            'planned' => TaskFieldOption::allows('planned', $board, $unplanned) ? $unplanned : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        if (OwnTasks::enabled()) {
            return [
                'name' => $schema->string()->description('Nome da task.')->required(),
                'board' => $schema->string()->enum(TaskBoard::values())->description('Quadro: funil, backlog ou tarefas (padrão tarefas).'),
                'fields' => $this->fieldsSchema($schema),
            ];
        }

        return [
            'name' => $schema->string()->description('Nome do card.')->required(),
            'fields' => $this->fieldsSchema($schema),
        ];
    }
}
