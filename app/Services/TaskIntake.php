<?php

namespace App\Services;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\PublicForm;
use App\Support\SprintRules;
use App\TaskBoard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Entrada de demandas e tickets de quem está logado (botões Nova Demanda e Novo Ticket e, depois, as ferramentas MCP)
 * quando `metrics.tasks_source` é "metrics", com quem abriu em created_by e os anexos em task_attachments:
 *
 * - Demanda: task no Funil com status "Novo" e o tipo escolhido (a opção equivalente do Funil, ou "Demanda" quando não
 *   há), igual à do formulário público (PublicForm): campos com
 *   coluna vão para ela, os demais para o fim da descrição.
 * - Ticket de suporte: igual ao card que o botão cria no Monday (SupportTicketService): Tarefas, Suporte, Backlog, não
 *   planejado, na sprint atual e com o comentário inicial.
 *
 * O histórico registra a criação com a origem "metrics" e o autor; com o espelho ligado, a task vai ao Monday pela fila.
 *
 * @phpstan-type DemandRequest array{title: string, requester: string, client: string, origin: string, type: string, module: string, description: string, affected: list<string>, solution?: string, requirements?: string, motivation: string, mrr?: string, severity: string}
 * @phpstan-type SupportTicket array{title: string, description: string, priority: string, client: string}
 */
class TaskIntake
{
    /** Valor de `metrics.tasks_source` que grava no Metrics; qualquer outro mantém o Monday. */
    public const SOURCE_METRICS = 'metrics';

    /** Campo do botão Nova Demanda => pergunta do formulário público de demanda. */
    private const DEMAND_FIELDS = ['origin' => 'origin', 'type' => 'category', 'module' => 'module', 'motivation' => 'motivation', 'mrr' => 'mrr', 'severity' => 'priority'];

    /** Nome do campo nas mensagens de opção inválida. */
    private const DEMAND_LABELS = ['origin' => 'Origem', 'type' => 'Tipo', 'module' => 'Módulo', 'motivation' => 'Motivação', 'mrr' => 'Possível MRR', 'severity' => 'Severidade'];

    public function __construct(private PublicFormService $forms, private TaskAttachmentService $attachments, private TaskCommentService $comments) {}

    /** As demandas e os tickets nascem no Metrics (e não no Monday)? */
    public static function usesMetrics(): bool
    {
        return config('metrics.tasks_source') === self::SOURCE_METRICS;
    }

    /**
     * Opções do botão Nova Demanda, no mesmo formato das lidas do Monday (FeatureRequestService::options).
     *
     * @return array{boardName: string, status: string, origin: list<string>, type: list<string>, module: list<string>, affected: list<string>, motivation: list<string>, mrr: list<string>, severity: list<string>, clients: list<string>, source: string}
     */
    public function demandOptions(): array
    {
        $options = [];
        foreach (self::DEMAND_FIELDS as $field => $key) {
            $options[$field] = $this->choices(PublicForm::Demand, $key);
        }

        return [
            'boardName' => TaskBoard::Funnel->label(), 'status' => PublicForm::STATUS, ...$options,
            'affected' => $this->choices(PublicForm::Demand, 'affected'), 'clients' => $this->knownClients(), 'source' => self::SOURCE_METRICS,
        ];
    }

    /**
     * Opções do botão Novo Ticket, no formato das lidas do Monday (SupportTicketService::options): prioridades de
     * Tarefas e a sprint atual (null quando não há sprint aberta hoje).
     *
     * @return array{priorities: list<string>, sprint: array{number: int, name: string}|null, boardName: string, status: string, source: string}
     */
    public function supportOptions(): array
    {
        $sprint = Sprint::current();

        return [
            'priorities' => $this->supportPriorities(),
            'sprint' => $sprint ? ['number' => (int) $sprint->number, 'name' => (string) $sprint->name] : null,
            'boardName' => TaskBoard::Tasks->label(), 'status' => $this->supportStatus(), 'source' => self::SOURCE_METRICS,
        ];
    }

    /**
     * Demanda (melhoria, feature, relatório...) aberta por quem está logado.
     *
     * @param  DemandRequest  $request
     * @param  list<UploadedFile>  $files
     *
     * @throws RuntimeException opção que não existe no formulário de demanda
     */
    public function createDemand(array $request, User $author, array $files = []): Task
    {
        foreach (self::DEMAND_FIELDS as $field => $key) {
            $value = trim((string) ($request[$field] ?? ''));
            if (($value !== '' || $field !== 'mrr') && ! in_array($value, $this->choices(PublicForm::Demand, $key), true)) {
                throw new RuntimeException(self::DEMAND_LABELS[$field].' inválido(a) para o Funil.');
            }
        }
        if (array_diff($request['affected'], $this->choices(PublicForm::Demand, 'affected')) !== []) {
            throw new RuntimeException('Quem é afetado tem uma opção que não existe no Funil.');
        }

        return $this->create(PublicForm::Demand, [
            'title' => $request['title'], 'requester_name' => $request['requester'] ?: $author->name, 'requester_email' => $author->email,
            'client' => $request['client'], 'origin' => $request['origin'], 'category' => $request['type'], 'module' => $request['module'],
            'priority' => $request['severity'], 'affected' => array_values(array_unique($request['affected'])), 'motivation' => $request['motivation'],
            'mrr' => $request['mrr'] ?? '', 'description' => $request['description'], 'solution' => $request['solution'] ?? '', 'requirements' => $request['requirements'] ?? '',
        ], $author, $files);
    }

    /**
     * Ticket de suporte aberto por quem está logado, igual ao que o botão cria no Monday (SupportTicketService::create):
     * em Tarefas, tipo Suporte, status Backlog, não planejado e na sprint atual (sem sprint aberta hoje, fica sem sprint).
     * O comentário inicial identifica quem abriu, guarda a descrição e recebe as imagens coladas na descrição.
     *
     * @param  SupportTicket  $ticket
     * @param  list<UploadedFile>  $files  anexados ao comentário inicial
     * @return array{task: Task, comment: TaskComment, sprint: Sprint|null}
     *
     * @throws RuntimeException prioridade que não existe em Tarefas
     */
    public function createSupportTicket(array $ticket, User $author, array $files = []): array
    {
        if (! in_array($ticket['priority'], $this->supportPriorities(), true)) {
            throw new RuntimeException('Prioridade inválida para este quadro.');
        }
        $sprint = Sprint::current();
        $board = TaskBoard::Tasks;

        $created = DB::transaction(function () use ($ticket, $author, $files, $sprint, $board): array {
            $task = Task::query()->create([
                'board' => $board,
                'name' => trim($ticket['title']),
                ...$this->supportAttributes($ticket['priority']),
                'client' => trim($ticket['client']) ?: null,
                'description' => trim($ticket['description']),
                'requester_name' => mb_substr($author->name, 0, 255),
                'requester_email' => mb_strtolower((string) $author->email),
                'created_by' => $author->getKey(),
                'position' => (int) Task::withTrashed()->where('board', $board->value)->max('position') + 1,
            ]);
            if ($sprint !== null) {
                $task->syncSprints([(int) $sprint->getKey()], $author);
            }
            $comment = $this->comments->create($task, $author,
                "Ticket de suporte aberto pelo botão Novo Ticket.\nCliente: {$ticket['client']}\n\n{$ticket['description']}", $files);

            return ['task' => $task, 'comment' => $comment, 'sprint' => $sprint];
        });
        Log::info('Ticket aberto pelo botão Novo Ticket no Metrics.', ['task' => $created['task']->getKey(), 'sprint' => $sprint?->number, 'user' => $author->email]);

        return $created;
    }

    /**
     * Chamado do formulário público de suporte, igual ao ticket do botão Novo Ticket: em Tarefas, tipo Suporte, status
     * Backlog, não planejado e na sprint atual. A urgência vira a prioridade de Tarefas equivalente (sem diferenciar
     * acento e maiúsculas) ou fica como veio. Como no Novo Ticket, o comentário inicial (assinado pelo solicitante) guarda
     * o cliente e a descrição e recebe os anexos; histórico com a origem "form" e aviso são do PublicFormService.
     *
     * @param  array<string, mixed>  $answers  respostas já validadas do formulário de suporte
     * @param  list<UploadedFile>  $files  anexados ao comentário inicial
     */
    public function submitSupportForm(array $answers, array $files = []): Task
    {
        $priority = trim((string) ($answers['priority'] ?? ''));
        $priority = collect($this->supportPriorities())
            ->first(fn (string $label): bool => SprintRules::normalize($label) === SprintRules::normalize($priority)) ?? $priority;

        return DB::transaction(function () use ($answers, $files, $priority): Task {
            $task = $this->forms->submit(PublicForm::Support, $answers, [], $this->supportAttributes($priority), Sprint::current());
            $client = trim((string) ($answers['client'] ?? ''));
            $comment = $task->comments()->create([
                'author_name' => mb_substr(trim((string) ($answers['requester_name'] ?? '')), 0, 255),
                'body' => "Chamado aberto pelo formulário público de suporte.\nCliente: {$client}\n\n".trim((string) ($answers['description'] ?? '')),
            ]);
            foreach ($files as $file) {
                $this->attachments->store($task, $file, null, $comment);
            }
            $task->recordEvent('comment', null, $comment->getKey(), null, 'form');

            return $task;
        });
    }

    /**
     * Colunas comuns a todo ticket de suporte em Tarefas.
     *
     * @return array{status: string, type: string, priority: string, planned: string|null}
     */
    private function supportAttributes(string $priority): array
    {
        return ['status' => $this->supportStatus(), 'type' => SupportTicketService::TYPE, 'priority' => $priority, 'planned' => $this->unplannedLabel()];
    }

    /**
     * Evidência da demanda, solta na task (o botão manda um arquivo por requisição).
     */
    public function attach(Task $task, UploadedFile $file, User $author): TaskAttachment
    {
        return $this->attachments->store($task, $file, $author);
    }

    /**
     * Imagem ou arquivo colado na descrição do ticket, anexado ao comentário inicial (como no Monday).
     */
    public function attachToComment(TaskComment $comment, UploadedFile $file, User $author): TaskAttachment
    {
        return $this->attachments->store($comment->task, $file, $author, $comment);
    }

    /**
     * Prioridades de Tarefas; sem opções cadastradas, as do formulário público de suporte.
     *
     * @return list<string>
     */
    public function supportPriorities(): array
    {
        $labels = array_column(TaskFieldOption::labels('priority', TaskBoard::Tasks), 'label');

        return $labels !== [] ? array_values(array_unique($labels)) : $this->choices(PublicForm::Support, 'priority');
    }

    /** Status do ticket: o rótulo "Backlog" das opções de Tarefas (sem diferenciar acento e maiúsculas), ou "Backlog". */
    public function supportStatus(): string
    {
        return $this->matchingLabel('status', fn (string $normalized): bool => $normalized === 'backlog') ?? SupportTicketService::STATUS;
    }

    /** Rótulo de não planejado nas opções de Tarefas; com opções e nenhum equivalente, fica vazio. */
    private function unplannedLabel(): ?string
    {
        if (TaskFieldOption::labels('planned', TaskBoard::Tasks) === []) {
            return SupportTicketService::UNPLANNED;
        }

        return $this->matchingLabel('planned', fn (string $normalized): bool => str_starts_with($normalized, 'nao planejad'));
    }

    /**
     * @param  callable(string): bool  $matches  recebe o rótulo normalizado (SprintRules::normalize)
     */
    private function matchingLabel(string $field, callable $matches): ?string
    {
        return collect(TaskFieldOption::labels($field, TaskBoard::Tasks))->pluck('label')
            ->first(fn (string $label): bool => $matches(SprintRules::normalize($label)));
    }

    /**
     * @param  array<string, mixed>  $answers  no formato das perguntas do formulário público
     * @param  list<UploadedFile>  $files
     */
    private function create(PublicForm $form, array $answers, User $author, array $files): Task
    {
        $text = fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';
        $task = DB::transaction(function () use ($form, $answers, $author, $files, $text): Task {
            $task = Task::query()->create([
                'board' => $form->board(),
                'name' => $text($answers['title']),
                'status' => PublicForm::STATUS,
                'type' => $this->forms->funnelType($form, $answers),
                'priority' => $this->forms->funnelPriority($answers),
                'client' => $text($answers['client'] ?? '') ?: null,
                'module' => $text($answers['module'] ?? '') ?: null,
                'description' => $this->forms->description($form, $answers),
                'requirements' => $text($answers['requirements'] ?? '') ?: null,
                'requester_name' => mb_substr($text($answers['requester_name']), 0, 255),
                'requester_email' => mb_strtolower($text($answers['requester_email'])),
                'created_by' => $author->getKey(),
                'position' => (int) Task::withTrashed()->where('board', $form->board()->value)->max('position') + 1,
            ]);
            foreach ($files as $file) {
                $this->attachments->store($task, $file, $author);
            }

            return $task;
        });
        Log::info('Task criada pelo botão Novo Ticket.', ['task' => $task->getKey(), 'form' => $form->value, 'user' => $author->email]);

        return $task;
    }

    /**
     * @return list<string>
     */
    private function choices(PublicForm $form, string $key): array
    {
        $field = collect($form->fields())->firstWhere('key', $key);

        return array_values($field['options'] ?? []);
    }

    /**
     * Clientes já usados nas tasks, para o formulário sugerir o nome escrito sempre do mesmo jeito.
     *
     * @return list<string>
     */
    private function knownClients(): array
    {
        $clients = Task::query()->whereNotNull('client')->where('client', '!=', '')->distinct()->pluck('client')
            ->map(fn (mixed $client): string => trim((string) $client))->filter()->unique()->values()->all();
        sort($clients, SORT_NATURAL | SORT_FLAG_CASE);

        return $clients;
    }
}
