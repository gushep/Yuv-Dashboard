<?php

namespace App\Mcp\Support;

use App\Models\BoardColumn;
use App\Models\Epic;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\Services\BoardColumns;
use App\Services\TaskAttachmentService;
use App\Services\TaskChangeReader;
use App\Services\TaskChecklistService;
use App\Services\TaskCommentService;
use App\Services\TaskService;
use App\Services\TaskTimeTracker;
use App\Support\SprintRules;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use RuntimeException;

/**
 * Caminho "metrics" das ferramentas do MCP: com METRICS_TASKS_SOURCE=metrics, os cards são as tasks próprias do Metrics
 * (Funil, Backlog e Tarefas) em vez do Monday. Acha a task pelo código no Metrics (task_id) ou pelo id do card no
 * Monday que ela espelha (item_id), confere a permissão do quadro pela TaskPolicy, traduz os campos enviados pela IA e
 * monta a saída (detalhe, comentários, anexos e checklist) com o código da task em `taskId`.
 */
final class OwnTasks
{
    /**
     * Campos editáveis das tasks: título mostrado ao time e tipo do valor.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const FIELDS = [
        'name' => ['Nome', 'text'],
        'status' => ['Status', 'status'],
        'type' => ['Tipo', 'status'],
        'priority' => ['Prioridade', 'status'],
        'planned' => ['Planejada', 'status'],
        'assignees' => ['Responsáveis', 'people'],
        'sprints' => ['Sprints', 'sprint'],
        'estimate_hours' => ['Tempo estimado', 'numbers'],
        'real_hours' => ['Tempo real', 'numbers'],
        'remaining_hours' => ['Esforço restante', 'numbers'],
        'impediment' => ['Impedimento', 'text'],
        'module' => ['Módulo', 'text'],
        'production_bug' => ['Bug produção', 'checkbox'],
        'rework' => ['Retrabalho', 'checkbox'],
        'new_feature' => ['Nova funcionalidade', 'checkbox'],
        'client' => ['Cliente', 'text'],
        'description' => ['Descrição', 'long_text'],
        'requirements' => ['Requisitos', 'long_text'],
        'starts_on' => ['Data início', 'date'],
        'completed_on' => ['Data de conclusão', 'date'],
        'epic_id' => ['Épico', 'epic'],
        'demand_id' => ['Demanda', 'task'],
    ];

    /** Outros nomes aceitos para os campos (já normalizados), como as colunas do Monday. */
    private const ALIASES = [
        'responsavel' => 'assignees', 'sprint' => 'sprints', 'estimativa' => 'estimate_hours', 'horas estimadas' => 'estimate_hours',
        'horas reais' => 'real_hours', 'horas restantes' => 'remaining_hours', 'restante revisado' => 'remaining_hours', 'epico' => 'epic_id', 'demanda de origem' => 'demand_id',
    ];

    /** Formato do valor de cada tipo de campo das tasks do Metrics. */
    public const FORMATS = [
        'text' => 'texto',
        'long_text' => 'texto longo (aceita HTML simples)',
        'status' => 'texto com um dos rótulos de options (sem options, texto livre)',
        'numbers' => 'número (ex.: 8 ou 2.5)',
        'checkbox' => 'true ou false',
        'date' => 'data AAAA-MM-DD',
        'people' => 'lista de ids de pessoas de options',
        'sprint' => 'lista de ids de sprints de options',
        'epic' => 'id do épico de options',
        'task' => 'código (taskId) da demanda no Metrics',
    ];

    /** Formato do valor de cada tipo de coluna personalizada (BoardColumnType), validado pelo BoardColumns. */
    public const CUSTOM_FORMATS = [
        'text' => 'texto (até 2.000 caracteres)',
        'long_text' => 'texto longo',
        'number' => 'número (ex.: 8 ou 2.5)',
        'date' => 'data AAAA-MM-DD',
        'status' => 'texto com um dos rótulos de options',
        'tags' => 'lista de rótulos de options',
        'people' => 'lista de ids de pessoas',
        'checkbox' => 'true ou false',
        'link' => 'link começando com http:// ou https://',
        'email' => 'e-mail',
        'phone' => 'telefone (números, espaços, parênteses, + ou -)',
        'timeline' => 'objeto {from: AAAA-MM-DD, to: AAAA-MM-DD}',
    ];

    /** Lançamentos de tempo mostrados nos detalhes da task (os mais recentes). */
    public const TIME_ENTRIES_LIMIT = 10;

    /** As ferramentas leem e gravam nas tasks próprias do Metrics (METRICS_TASKS_SOURCE=metrics). */
    public static function enabled(): bool
    {
        return config('metrics.tasks_source') === 'metrics';
    }

    /** A pessoa pode fazer a ação em algum dos quadros (para mostrar a ferramenta). */
    public static function allowedSomewhere(User $user, TaskAction $action): bool
    {
        return collect(TaskBoard::cases())->contains(fn (TaskBoard $board): bool => $user->can('task-action', [$board, $action]));
    }

    /**
     * Regras de validação dos argumentos que identificam a task.
     *
     * @return array<string, list<string>>
     */
    public static function identifierRules(): array
    {
        return [
            'task_id' => ['nullable', 'integer', 'min:1', 'required_without:item_id'],
            'item_id' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function identifierMessages(): array
    {
        return [
            'task_id.required_without' => 'Informe o código da task (task_id) ou o id do card no Monday (item_id).',
            'task_id.integer' => 'O código da task deve ser um número.',
            'item_id.regex' => 'O id do card deve ter só números.',
        ];
    }

    /**
     * Argumentos que identificam a task no esquema da ferramenta.
     *
     * @return array<string, Type>
     */
    public static function identifierSchema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->description('Código da task no Metrics (taskId).'),
            'item_id' => $schema->string()->description('Id do card no Monday que a task espelha (só números). Use quando não souber o taskId.'),
        ];
    }

    /**
     * Task pelo código no Metrics ou pelo id do card no Monday, conferindo a ação no quadro dela.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws RuntimeException
     */
    public static function find(array $data, User $user, string $ability = 'view'): Task
    {
        $task = isset($data['task_id'])
            ? Task::query()->find((int) $data['task_id'])
            : Task::query()->where('monday_item_id', (string) ($data['item_id'] ?? ''))->first();
        if ($task === null) {
            throw new RuntimeException('Task não encontrada no Metrics.');
        }
        self::authorize($user, $ability, $task);

        return $task;
    }

    /**
     * Confere a permissão pela TaskPolicy; sem ela, recusa com o quadro e a ação.
     *
     * @param  Task|array<int, mixed>  $arguments
     *
     * @throws RuntimeException
     */
    public static function authorize(User $user, string $ability, Task|array $arguments): void
    {
        if ($user->can($ability, $arguments)) {
            return;
        }
        $board = match (true) {
            $arguments instanceof Task => $arguments->board,
            ($arguments[0] ?? null) instanceof Task => $user->can($ability, [$arguments[0]]) ? TaskBoard::tryFrom((string) ($arguments[1] instanceof TaskBoard ? $arguments[1]->value : $arguments[1])) : $arguments[0]->board,
            ($arguments[1] ?? null) instanceof TaskBoard => $arguments[1],
            default => TaskBoard::tryFrom((string) ($arguments[1] ?? '')),
        };
        $action = match ($ability) {
            'view', 'viewAny' => 'ver', 'update' => 'editar', 'move' => 'mover', 'archive' => 'arquivar', 'comment' => 'comentar', 'create' => 'criar', default => $ability,
        };

        throw new RuntimeException("Sua conta não tem permissão para {$action} tasks no quadro {$board?->label()} do Metrics.");
    }

    /**
     * Traduz os campos enviados pela IA (chave técnica, título ou nome alternativo) para os campos da task. Valor
     * vazio limpa o campo. Chaves `custom:<chave>` vão para o payload `custom` (colunas personalizadas do quadro),
     * validado como no PATCH /api/tasks.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    public static function fields(array $fields): array
    {
        $byTitle = [];
        foreach (self::FIELDS as $key => [$title]) {
            $byTitle[SprintRules::normalize($title)] = $key;
            $byTitle[SprintRules::normalize(str_replace('_', ' ', $key))] = $key;
        }
        $mapped = [];
        foreach ($fields as $name => $value) {
            if (str_starts_with((string) $name, BoardColumn::CUSTOM_PREFIX)) {
                $mapped['custom'][substr((string) $name, strlen(BoardColumn::CUSTOM_PREFIX))] = $value;

                continue;
            }
            $normalized = SprintRules::normalize((string) $name);
            $key = array_key_exists((string) $name, self::FIELDS) ? (string) $name : ($byTitle[$normalized] ?? self::ALIASES[$normalized] ?? null);
            if ($key === null) {
                throw new RuntimeException("Campo não encontrado nas tasks do Metrics: {$name}.");
            }
            $type = self::FIELDS[$key][1];
            $mapped[$key] = match (true) {
                in_array($type, ['people', 'sprint'], true) => $value === '' || $value === null ? [] : array_values((array) $value),
                $type === 'checkbox' => $value === '' || $value === null ? false : $value,
                $value === '' && $key !== 'name' => null,
                default => $value,
            };
        }

        return $mapped;
    }

    /**
     * Campos editáveis de um quadro com as opções válidas e o formato do valor.
     *
     * @return list<array<string, mixed>>
     */
    public static function options(TaskBoard $board): array
    {
        $people = User::query()->orderBy('name')->get()->filter(fn (User $user): bool => $user->canAccessScreen(Screen::RawData))
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->values()->all();
        $current = Sprint::current();
        $sprints = Sprint::query()->whereNull('completed_at')->orderBy('number')->get()
            ->map(fn (Sprint $sprint): array => ['id' => $sprint->id, 'number' => $sprint->number, 'name' => $sprint->name, 'atual' => $current?->is($sprint) ?? false])->all();
        $epics = Epic::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])
            ->map(fn (Epic $epic): array => ['id' => $epic->id, 'name' => $epic->name])->all();

        $campos = [];
        foreach (self::FIELDS as $key => [$title, $type]) {
            $options = match ($type) {
                'status' => array_column(TaskFieldOption::labels($key, $board), 'label'),
                'people' => $people,
                'sprint' => $sprints,
                'epic' => $epics,
                default => null,
            };
            $campos[] = array_filter(['id' => $key, 'title' => $title, 'type' => $type, 'options' => $options, 'formato' => self::FORMATS[$type]], fn (mixed $value): bool => $value !== null);
        }

        return $campos;
    }

    /**
     * Colunas do quadro na ordem das telas (fixas e personalizadas), com o tipo, as opções e a chave a usar em `fields`
     * (`campo`: o campo da task nas fixas; `custom:<chave>` nas personalizadas; ausente quando não se edita por ali).
     *
     * @return list<array<string, mixed>>
     */
    public static function columns(TaskBoard $board): array
    {
        return array_map(fn (array $column): array => array_filter([
            'key' => $column['key'],
            'label' => $column['label'],
            'type' => $column['type'],
            'fixa' => $column['system'],
            'oculta' => $column['hidden'],
            'campo' => $column['system'] ? (isset(self::FIELDS[$column['field'] ?? '']) ? $column['field'] : null) : $column['key'],
            'options' => $column['options'] === [] ? null : array_column($column['options'], 'label'),
            'formato' => $column['system'] ? null : (self::CUSTOM_FORMATS[$column['type']] ?? 'texto'),
        ], fn (mixed $value): bool => $value !== null), app(BoardColumns::class)->screenColumns($board));
    }

    /**
     * Valores das colunas personalizadas da task com o rótulo e o tipo de cada coluna.
     *
     * @return list<array{key: string, label: string, type: string, value: mixed}>
     */
    public static function customValues(Task $task): array
    {
        $values = app(BoardColumns::class)->valuesOf($task);
        $columns = app(BoardColumns::class)->customColumns($task->board);

        return collect($values)->map(fn (mixed $value, string $key): array => [
            'key' => BoardColumn::CUSTOM_PREFIX.$key,
            'label' => (string) ($columns->get($key)?->label ?? $key),
            'type' => (string) $columns->get($key)?->type->value,
            'value' => $value,
        ])->values()->all();
    }

    /**
     * Títulos dos campos alterados (os das colunas personalizadas pelo rótulo atual), para as respostas das gravações.
     *
     * @param  array<string, mixed>  $fields  campos já traduzidos por fields()
     * @return list<string>
     */
    public static function fieldTitles(array $fields, TaskBoard $board): array
    {
        $columns = isset($fields['custom']) ? app(BoardColumns::class)->customColumns($board) : collect();
        $titles = [];
        foreach ($fields as $key => $value) {
            if ($key !== 'custom') {
                $titles[] = self::FIELDS[$key][0];

                continue;
            }
            foreach (array_keys((array) $value) as $customKey) {
                $titles[] = (string) ($columns->get($customKey)?->label ?? $customKey);
            }
        }

        return $titles;
    }

    /**
     * Rastreamento de tempo da task: total lançado, se o cronômetro da pessoa está rodando e os últimos lançamentos.
     *
     * @return array<string, mixed>
     */
    public static function timeTracking(Task $task, User $viewer): array
    {
        $summary = app(TaskTimeTracker::class)->summary($task, $viewer);

        return [
            'totalSeconds' => $summary['totalSeconds'],
            'totalHours' => round($summary['totalSeconds'] / 3600, 2),
            'runningSince' => $summary['runningSince'],
            'entriesCount' => count($summary['entries']),
            'entries' => array_slice($summary['entries'], 0, self::TIME_ENTRIES_LIMIT),
        ];
    }

    /**
     * Task completa para a IA: o detalhe da API (com o histórico inteiro, se pedido), comentários, anexos e checklist.
     *
     * @return array<string, mixed>
     */
    public static function card(Task $task, User $viewer, bool $fullHistory = false): array
    {
        $comments = app(TaskCommentService::class);
        $attachments = app(TaskAttachmentService::class);
        $detail = app(TaskService::class)->detail($task, $fullHistory ? null : TaskService::HISTORY_LIMIT);

        return [
            'taskId' => $task->id,
            ...$detail,
            'url' => self::link($task),
            'comments' => $task->comments()->get()->map(fn (TaskComment $comment): array => $comments->payload($comment, $viewer))->values()->all(),
            'attachments' => $task->attachments()->whereNull('task_comment_id')->with('user')->get()
                ->filter(fn (TaskAttachment $attachment): bool => $attachments->isVisible($attachment))
                ->map(fn (TaskAttachment $attachment): array => $attachments->payload($attachment))->values()->all(),
            'checklist' => app(TaskChecklistService::class)->items($task),
            'colunasPersonalizadas' => self::customValues($task),
            'rastreamentoDeTempo' => self::timeTracking($task, $viewer),
        ];
    }

    /**
     * Linha curta da task, para as respostas das gravações.
     *
     * @return array<string, mixed>
     */
    public static function summary(Task $task): array
    {
        return ['taskId' => $task->id, 'id' => $task->id, 'name' => $task->name, 'board' => $task->board->value, 'quadro' => $task->board->label(), 'status' => $task->status, 'url' => self::link($task)];
    }

    /** Link que abre a task no modal do Metrics (nada leva ao Monday). */
    public static function link(Task $task): string
    {
        return TaskChangeReader::itemLink((string) ($task->monday_item_id ?: $task->id));
    }
}
