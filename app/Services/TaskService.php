<?php

namespace App\Services;

use App\Http\Requests\TaskRequest;
use App\Models\Epic;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskEvent;
use App\Models\User;
use App\Support\TaskStatuses;
use App\TaskBoard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Gravações e formato de saída das tasks próprias do Metrics, usados pela API (TaskController) e pelo MCP: criar,
 * editar, levar a demanda para a execução e arquivar. O histórico de cada campo vem do TaskObserver
 * (autor = pessoa logada); responsáveis e sprints registram o autor informado. A permissão é conferida por quem chama.
 */
class TaskService
{
    /** Linhas do histórico resumido no detalhe da task. */
    public const HISTORY_LIMIT = 20;

    /** Rótulos do histórico para campos que não são colunas da task. */
    private const EVENT_LABELS = ['assignees' => 'Responsáveis', 'sprints' => 'Sprints', 'flow' => 'Fluxo', 'duplicated' => 'Duplicação'];

    /** Passo do fluxo (TaskFlow) => texto do histórico. */
    private const FLOW_TEXTS = ['approved' => 'Aprovada', 'rejected' => 'Recusada', 'planned' => 'Planejada', 'support' => 'Encaminhada para Sustentação'];

    /**
     * Nomes já consultados para o histórico, por tipo e id.
     *
     * @var array<string, array<int, string>>
     */
    private array $eventNames = [];

    /**
     * Valida os campos de criação (sem task) ou de edição parcial com as mesmas regras e mensagens da API.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $input, ?Task $task = null): array
    {
        $request = new TaskRequest;
        $validator = Validator::make($input, TaskRequest::rulesFor($task), $request->messages(), $request->attributes());
        $validator->after(function ($validator) use ($input, $task): void {
            $board = $task?->board ?? (array_key_exists('board', $input) ? TaskBoard::tryFrom((string) $input['board']) : null);
            foreach (TaskRequest::optionErrors($board, $input) as $field => $message) {
                if (! $validator->errors()->has($field)) {
                    $validator->errors()->add($field, $message);
                }
            }
        });

        return $validator->validate();
    }

    /**
     * Cria a task no fim do quadro (ou na posição informada), com responsáveis e sprints.
     *
     * @param  array<string, mixed>  $data  campos validados; assignees e sprints são listas de ids
     */
    public function create(array $data, User $actor): Task
    {
        $data = $this->statusForNewSprint($data, []);

        return DB::transaction(function () use ($data, $actor): Task {
            $fields = collect($data)->except(['assignees', 'sprints', 'custom', 'confirm_leave_sprint'])->all();
            $task = Task::create([
                ...$fields,
                'created_by' => $actor->id,
                'position' => $fields['position'] ?? $this->nextPosition(TaskBoard::from($fields['board'] instanceof TaskBoard ? $fields['board']->value : $fields['board'])),
            ]);
            $this->syncRelations($task, $data, $actor);
            if ((array) ($data['sprints'] ?? []) !== []) {
                app(TaskFlow::class)->enterExecution($task);
            }

            return $task;
        });
    }

    /**
     * Edita os campos informados, inclusive responsáveis e sprints, com a regra status × sprint (16/12/2026):
     *
     * - card numa sprint só fica com um dos 6 status de sprint (TaskStatuses::SPRINT). Mudar o status para fora deles
     *   sem `$confirmLeaveSprint` é recusado (LeavesSprintException, 409 na API); com a confirmação, o card sai de todas
     *   as sprints, volta para a etapa do status (TaskFlow::boardForStatus) e a movimentação vira comentário na task;
     * - colocar o card numa sprint com um status de fora dos 6 muda o status para "A fazer", e o card vai para a etapa
     *   execução.
     *
     * @param  array<string, mixed>  $data  campos validados
     *
     * @throws LeavesSprintException
     */
    public function update(Task $task, array $data, User $actor, bool $confirmLeaveSprint = false): Task
    {
        $leaving = $this->sprintsLeftByStatus($task, $data);
        if ($leaving !== [] && ! $confirmLeaveSprint) {
            throw LeavesSprintException::for((string) $task->name, (string) $data['status'], $leaving);
        }
        if ($leaving !== []) {
            $data['sprints'] = [];
        } else {
            $data = $this->statusForNewSprint($data, $task->sprints()->pluck('sprints.id')->map(fn (mixed $id): int => (int) $id)->all(), $task);
        }
        $this->ensurePlannedKeptWithSprint($task, $data);
        DB::transaction(function () use ($task, $data, $actor, $leaving): void {
            $task->update(collect($data)->except(['assignees', 'sprints', 'custom', 'confirm_leave_sprint'])->all());
            $this->syncRelations($task, $data, $actor);
            $flow = app(TaskFlow::class);
            if ($leaving !== []) {
                $flow->afterLeavingSprints($task, $leaving, $actor);
            } elseif (array_key_exists('sprints', $data) && (array) $data['sprints'] !== []) {
                $flow->enterExecution($task);
            }
        });

        return $task;
    }

    /**
     * Sprints (nomes) de que o card sairia com a mudança de status pedida: o status muda para fora dos 6 de sprint e o
     * card continuaria em alguma sprint. Vazio quando a mudança não tira o card de sprint nenhuma.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function sprintsLeftByStatus(Task $task, array $data): array
    {
        if (! array_key_exists('status', $data) || $data['status'] === $task->status || TaskStatuses::allowedInSprint($data['status'])) {
            return [];
        }
        $current = $task->sprints()->pluck('sprints.id')->map(fn (mixed $id): int => (int) $id)->all();

        return TaskFlow::sprintNames($current);
    }

    /**
     * Card que entra numa sprint (campo sprints com alguma sprint nova) com um status de fora dos 6 de sprint passa a
     * "A fazer" (como está no catálogo).
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $currentSprints
     * @return array<string, mixed>
     */
    private function statusForNewSprint(array $data, array $currentSprints, ?Task $task = null): array
    {
        if (! array_key_exists('sprints', $data)) {
            return $data;
        }
        $added = array_diff(array_map('intval', (array) $data['sprints']), $currentSprints);
        $status = array_key_exists('status', $data) ? $data['status'] : $task?->status;
        if ($added !== [] && ! TaskStatuses::allowedInSprint($status)) {
            $data['status'] = app(TaskFlow::class)->statusLabel(TaskStatuses::TO_DO);
        }

        return $data;
    }

    /**
     * Task com sprint não pode ficar com a Planejada vazia (regra desde 14/12/2026). Quem tira a task de todas as
     * sprints na mesma edição pode limpar o campo.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function ensurePlannedKeptWithSprint(Task $task, array $data): void
    {
        if (! array_key_exists('planned', $data) || filled($data['planned'])) {
            return;
        }
        $hasSprint = array_key_exists('sprints', $data) ? (array) $data['sprints'] !== [] : $task->sprints()->exists();
        if ($hasSprint) {
            throw ValidationException::withMessages(['planned' => 'Task com sprint precisa ter a Planejada preenchida: Planejada (entrou pela planning) ou Não Planejado.']);
        }
    }

    /**
     * "Gerar task": leva a própria demanda (etapa demanda ou backlog) para a execução, sem sprint e sem cópia
     * (TaskFlow::toExecution). O nome informado renomeia a task.
     *
     * @throws ValidationException
     */
    public function generate(Task $demand, User $actor, ?string $name = null, ?string $status = null): Task
    {
        $this->ensureIsDemand($demand);

        return DB::transaction(function () use ($demand, $name, $status): Task {
            if (filled($name) && $name !== $demand->name) {
                $demand->update(['name' => $name]);
            }

            return app(TaskFlow::class)->toExecution($demand, $status);
        });
    }

    /**
     * Só demandas e itens do backlog vão para a execução (a task que já está em execução não vai de novo).
     *
     * @throws ValidationException
     */
    public function ensureIsDemand(Task $task): void
    {
        if ($task->board === TaskBoard::Tasks) {
            throw ValidationException::withMessages(['task' => 'Esta task já está em execução.']);
        }
    }

    public function archive(Task $task): Task
    {
        if ($task->archived_at === null) {
            $task->update(['archived_at' => now()]);
        }

        return $task;
    }

    public function unarchive(Task $task): Task
    {
        $task->update(['archived_at' => null]);

        return $task;
    }

    public function nextPosition(TaskBoard $board): int
    {
        return (int) Task::withTrashed()->where('board', $board->value)->max('position') + 1;
    }

    /**
     * Linha da task nas listas.
     *
     * @return array<string, mixed>
     */
    public function present(Task $task, bool $withPreviews = false): array
    {
        return [
            'id' => $task->id,
            'board' => $task->board->value,
            'boardLabel' => $task->board->label(),
            'name' => $task->name,
            'status' => $task->status,
            'type' => $task->type,
            'priority' => $task->priority,
            'planned' => $task->planned,
            'estimateHours' => $task->estimate_hours === null ? null : (float) $task->estimate_hours,
            'realHours' => $task->real_hours === null ? null : (float) $task->real_hours,
            'remainingHours' => $task->remaining_hours === null ? null : (float) $task->remaining_hours,
            'impediment' => $task->impediment,
            'module' => $task->module,
            'productionBug' => (bool) $task->production_bug,
            'rework' => (bool) $task->rework,
            'newFeature' => (bool) $task->new_feature,
            'client' => $task->client,
            'startsOn' => $task->starts_on?->toDateString(),
            'completedOn' => $task->completed_on?->toDateString(),
            'epic' => $task->epic ? ['id' => $task->epic->id, 'name' => $task->epic->name] : null,
            'demandId' => $task->demand_id,
            'position' => (int) $task->position,
            'assignees' => $task->assignees->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->values()->all(),
            'historicalAssignees' => $task->historicalAssigneeNames(),
            'sprints' => $task->sprints->map(fn (Sprint $sprint): array => ['id' => $sprint->id, 'number' => $sprint->number, 'name' => $sprint->name])->values()->all(),
            'commentsCount' => (int) ($task->comments_count ?? 0),
            'attachmentsCount' => (int) ($task->attachments_count ?? 0),
            'mondayItemId' => $task->monday_item_id,
            'archivedAt' => $task->archived_at?->toIso8601String(),
            'deletedAt' => $task->deleted_at?->toIso8601String(),
            'createdAt' => $task->created_at?->toIso8601String(),
            'updatedAt' => $task->updated_at?->toIso8601String(),
            'timeTracking' => $this->timeTracking($task),
            'createdBy' => $task->relationLoaded('creator') && $task->creator ? ['id' => $task->creator->id, 'name' => $task->creator->name] : null,
            'custom' => (object) app(BoardColumns::class)->valuesOf($task),
            ...($withPreviews ? [
                'description' => $this->textPreview($task->description),
                'requirements' => $this->textPreview($task->requirements),
            ] : []),
            'can' => $this->abilities($task),
        ];
    }

    private function textPreview(?string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['</p>', '</li>', '<br>', '<br />'], ' ', $html ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return Str::limit(Str::squish($text), 160);
    }

    /**
     * Total do rastreamento de tempo (lançamentos encerrados) e desde quando roda o cronômetro da pessoa autenticada.
     * A lista carrega a soma (withSum) e os cronômetros rodando de antemão; fora dela, consulta.
     *
     * @return array{seconds: int, runningSince: string|null}
     */
    public function timeTracking(Task $task): array
    {
        $userId = auth()->id();
        $seconds = array_key_exists('time_entries_sum_seconds', $task->getAttributes())
            ? (int) $task->getAttribute('time_entries_sum_seconds')
            : (int) $task->timeEntries()->sum('seconds');
        $running = $userId === null ? null : ($task->relationLoaded('runningTimeEntries')
            ? $task->runningTimeEntries->firstWhere('user_id', $userId)
            : $task->runningTimeEntries()->where('user_id', $userId)->first());

        return ['seconds' => $seconds, 'runningSince' => $running?->started_at->toIso8601String()];
    }

    /**
     * O que a pessoa autenticada pode fazer na task, pela TaskPolicy (quadro da task e permissões dela nesse quadro).
     * Duplicar e gerar a task de execução exigem poder criar no quadro de destino; restaurar vale como excluir. Aprovar
     * e recusar valem só no Funil, com as mesmas regras das rotas do TaskFlow, e somem depois da decisão (demanda
     * aprovada ou recusada). Encaminhar para a Sustentação vale para a task na Triagem, com a permissão de aprovar.
     *
     * @return array{edit: bool, move: bool, archive: bool, delete: bool, comment: bool, duplicate: bool, generate: bool, approve: bool, reject: bool, support: bool}
     */
    public function abilities(Task $task): array
    {
        $edit = Gate::allows('update', $task);
        $comment = Gate::allows('comment', $task);
        $undecided = $task->board === TaskBoard::Funnel && app(TaskFlow::class)->decision($task) === null;

        return [
            'edit' => $edit,
            'move' => Gate::allows('move', $task),
            'archive' => Gate::allows('archive', $task),
            'delete' => Gate::allows('delete', $task),
            'comment' => $comment,
            'duplicate' => Gate::allows('create', [Task::class, $task->board]),
            'generate' => $task->board !== TaskBoard::Tasks && Gate::allows('create', [Task::class, TaskBoard::Tasks]),
            'approve' => $undecided && Gate::allows('derive', [$task, TaskBoard::Backlog]),
            'reject' => $undecided && $edit && $comment,
            'support' => TaskFlow::inTriage($task) && Gate::allows('derive', [$task, TaskBoard::Tasks]),
        ];
    }

    /**
     * Uma linha do histórico da task.
     *
     * `fromText`/`toText` trazem o valor legível quando o guardado é um código: nomes no lugar dos ids de responsáveis,
     * sprints, épico e demanda (lista vazia = "vazio") e o passo do fluxo traduzido; nos demais campos, null.
     *
     * @return array{field: string, label: string, from: mixed, to: mixed, fromText: string|null, toText: string|null, source: string, user: array{id: int, name: string}|null, occurredAt: string}
     */
    public function presentEvent(TaskEvent $event): array
    {
        return [
            'field' => $event->field,
            'label' => self::EVENT_LABELS[$event->field] ?? Task::TRACKED[$event->field] ?? app(BoardColumns::class)->historyLabel($event->field) ?? $event->field,
            'from' => $event->from_value,
            'to' => $event->to_value,
            'fromText' => $this->eventText($event, $event->from_value),
            'toText' => $this->eventText($event, $event->to_value),
            'source' => $event->source,
            'user' => $event->user ? ['id' => $event->user->id, 'name' => $event->user->name] : null,
            'occurredAt' => $event->occurred_at->toIso8601String(),
        ];
    }

    /**
     * Valor legível de uma ponta do histórico, ou null quando o próprio valor já serve.
     */
    private function eventText(TaskEvent $event, mixed $value): ?string
    {
        return match ($event->field) {
            'assignees' => $this->names('user', $value),
            'sprints' => $this->names('sprint', $value),
            'epic_id' => $this->names('epic', $value === null ? [] : [$value]),
            'demand_id' => $this->names('task', $value === null ? [] : [$value]),
            'flow' => is_string($value) && isset(self::FLOW_TEXTS[$value]) ? self::FLOW_TEXTS[$value].($value === 'planned' ? $this->plannedSprintSuffix($event) : '') : null,
            default => null,
        };
    }

    /**
     * Nomes dos ids (responsáveis, sprints, épicos ou tasks), separados por vírgula; lista vazia = "vazio"; id que não
     * existe mais aparece como #id.
     */
    private function names(string $kind, mixed $ids): ?string
    {
        if ($ids === null || $ids === []) {
            return 'vazio';
        }
        if (! is_array($ids)) {
            return null;
        }
        $ids = array_values(array_filter(array_map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids)));
        $missing = array_values(array_diff($ids, array_keys($this->eventNames[$kind] ?? [])));
        if ($missing !== []) {
            $found = match ($kind) {
                'user' => User::query()->whereKey($missing)->pluck('name', 'id')->all(),
                'sprint' => Sprint::query()->whereKey($missing)->get(['id', 'number', 'name'])
                    ->mapWithKeys(fn (Sprint $sprint): array => [$sprint->id => filled($sprint->name) ? (string) $sprint->name : "Sprint {$sprint->number}"])->all(),
                'epic' => Epic::query()->whereKey($missing)->pluck('name', 'id')->all(),
                default => Task::withTrashed()->whereKey($missing)->get(['id', 'name'])->mapWithKeys(fn (Task $task): array => [$task->id => "#{$task->id} {$task->name}"])->all(),
            };
            foreach ($missing as $id) {
                $this->eventNames[$kind][$id] = (string) ($found[$id] ?? "#{$id}");
            }
        }

        return implode(', ', array_map(fn (int $id): string => $this->eventNames[$kind][$id], $ids)) ?: 'vazio';
    }

    /**
     * " na <sprint>" do planejamento, ou vazio: a primeira sprint da própria task (desde 15/12/2026 a task planejada é a
     * mesma) ou, nos planejamentos antigos, da cópia gerada em Tarefas (a última criada até o passo).
     */
    private function plannedSprintSuffix(TaskEvent $event): string
    {
        $planned = Task::withTrashed()->where('demand_id', $event->task_id)->where('board', TaskBoard::Tasks->value)
            ->where('created_at', '<=', $event->occurred_at)->latest('created_at')->latest('id')->first()
            ?? Task::withTrashed()->find($event->task_id);
        $sprintId = $planned?->sprints()->orderBy('number')->value('sprints.id');

        return $sprintId === null ? '' : ' na '.$this->names('sprint', [$sprintId]);
    }

    /**
     * Detalhe da task: a linha da lista mais textos, demanda, tasks derivadas, autor e o histórico mais recente
     * (sem limite, o histórico inteiro).
     *
     * @return array<string, mixed>
     */
    public function detail(Task $task, ?int $historyLimit = self::HISTORY_LIMIT): array
    {
        $task->load(['assignees:id,name', 'sprints:id,number,name', 'epic:id,name', 'creator:id,name', 'demand:id,name,board,status', 'derived:id,name,board,status,demand_id', 'customValues.column'])
            ->loadCount(['comments', 'attachments', 'events']);
        $history = $task->events()->with('user:id,name')->reorder()->latest('occurred_at')->latest('id')
            ->when($historyLimit !== null, fn ($query) => $query->limit($historyLimit))->get();

        return [
            ...$this->present($task),
            'description' => $task->description,
            'requirements' => $task->requirements,
            'createdBy' => $task->creator ? ['id' => $task->creator->id, 'name' => $task->creator->name] : null,
            'demand' => $task->demand && Gate::allows('view', $task->demand) ? $this->reference($task->demand) : null,
            'derived' => $task->derived->filter(fn (Task $derived): bool => Gate::allows('view', $derived))->map(fn (Task $derived): array => $this->reference($derived))->values()->all(),
            'requester' => filled($task->requester_name) || filled($task->requester_email) ? ['name' => $task->requester_name, 'email' => $task->requester_email] : null,
            'maxUploadBytes' => (int) min(UploadedFile::getMaxFilesize(), TaskAttachment::MAX_KILOBYTES * 1024),
            'eventsCount' => (int) $task->events_count,
            'history' => $history->map(fn (TaskEvent $event): array => $this->presentEvent($event))->all(),
        ];
    }

    /**
     * @return array{id: int, name: string, board: string, status: ?string}
     */
    public function reference(Task $task): array
    {
        return ['id' => $task->id, 'name' => $task->name, 'board' => $task->board->value, 'status' => $task->status];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncRelations(Task $task, array $data, User $actor): void
    {
        if (array_key_exists('assignees', $data)) {
            $task->syncAssignees(array_map('intval', (array) $data['assignees']), $actor);
        }
        if (array_key_exists('sprints', $data)) {
            $task->syncSprints(array_map('intval', (array) $data['sprints']), $actor);
        }
        if (filled($data['custom'] ?? null)) {
            app(BoardColumns::class)->apply($task, (array) $data['custom'], $actor);
        }
    }
}
