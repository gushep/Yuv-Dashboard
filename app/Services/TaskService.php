<?php

namespace App\Services;

use App\Http\Requests\TaskRequest;
use App\Models\Epic;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskEvent;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Gravações e formato de saída das tasks próprias do Metrics, usados pela API (TaskController) e pelo MCP: criar,
 * editar, mover de quadro, gerar a task a partir da demanda e arquivar. O histórico de cada campo vem do TaskObserver
 * (autor = pessoa logada); responsáveis e sprints registram o autor informado. A permissão é conferida por quem chama.
 */
class TaskService
{
    /** Linhas do histórico resumido no detalhe da task. */
    public const HISTORY_LIMIT = 20;

    /** Rótulos do histórico para campos que não são colunas da task. */
    private const EVENT_LABELS = ['assignees' => 'Responsáveis', 'sprints' => 'Sprints', 'flow' => 'Fluxo', 'duplicated' => 'Duplicação'];

    /** Passo do fluxo (TaskFlow) => texto do histórico. */
    private const FLOW_TEXTS = ['approved' => 'Aprovada', 'rejected' => 'Recusada', 'planned' => 'Planejada'];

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
            $board = array_key_exists('board', $input) ? TaskBoard::tryFrom((string) $input['board']) : $task?->board;
            foreach (TaskRequest::optionErrors($board, $input, $task) as $field => $message) {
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
        return DB::transaction(function () use ($data, $actor): Task {
            $fields = collect($data)->except(['assignees', 'sprints', 'custom'])->all();
            $task = Task::create([
                ...$fields,
                'created_by' => $actor->id,
                'position' => $fields['position'] ?? $this->nextPosition(TaskBoard::from($fields['board'] instanceof TaskBoard ? $fields['board']->value : $fields['board'])),
            ]);
            $this->syncRelations($task, $data, $actor);

            return $task;
        });
    }

    /**
     * Edita os campos informados, inclusive responsáveis e sprints.
     *
     * @param  array<string, mixed>  $data  campos validados
     */
    public function update(Task $task, array $data, User $actor): Task
    {
        $this->ensurePlannedKeptWithSprint($task, $data);
        DB::transaction(function () use ($task, $data, $actor): void {
            $task->update(collect($data)->except(['assignees', 'sprints', 'custom'])->all());
            $this->syncRelations($task, $data, $actor);
        });

        return $task;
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
     * Leva a task para outro quadro, opcionalmente já com o status de lá.
     */
    public function move(Task $task, TaskBoard $board, ?string $status = null, bool $withStatus = false): Task
    {
        $task->update(['board' => $board, ...($withStatus ? ['status' => $status] : [])]);

        return $task;
    }

    /**
     * Gera em Tarefas a task que vai executar a demanda do Funil ou do Backlog, ligada a ela por demand_id, pelo mesmo
     * caminho do fluxo (TaskFlow::derive): os campos copiados e as opções conferidas no destino são os de lá.
     *
     * @throws ValidationException
     */
    public function generate(Task $demand, User $actor, ?string $name = null, ?string $status = null): Task
    {
        $this->ensureIsDemand($demand);

        return app(TaskFlow::class)->derive($demand, TaskBoard::Tasks, $actor, [
            'name' => $name ?? $demand->name,
            'status' => $status,
        ]);
    }

    /**
     * Só demandas do Funil ou do Backlog geram tasks em Tarefas.
     *
     * @throws ValidationException
     */
    public function ensureIsDemand(Task $task): void
    {
        if ($task->board === TaskBoard::Tasks) {
            throw ValidationException::withMessages(['task' => 'Só demandas do Funil ou do Backlog geram tasks em Tarefas.']);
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
     * e recusar valem só no Funil e planejar na sprint só no Backlog, com as mesmas regras das rotas do TaskFlow, e
     * somem depois da decisão (demanda aprovada ou recusada, item já planejado).
     *
     * @return array{edit: bool, move: bool, archive: bool, delete: bool, comment: bool, duplicate: bool, generate: bool, approve: bool, reject: bool, plan: bool}
     */
    public function abilities(Task $task): array
    {
        $edit = Gate::allows('update', $task);
        $comment = Gate::allows('comment', $task);
        $undecided = $task->board !== TaskBoard::Tasks && app(TaskFlow::class)->decision($task) === null;

        return [
            'edit' => $edit,
            'move' => Gate::allows('move', $task),
            'archive' => Gate::allows('archive', $task),
            'delete' => Gate::allows('delete', $task),
            'comment' => $comment,
            'duplicate' => Gate::allows('create', [Task::class, $task->board]),
            'generate' => $task->board !== TaskBoard::Tasks && Gate::allows('create', [Task::class, TaskBoard::Tasks]),
            'approve' => $task->board === TaskBoard::Funnel && $undecided && Gate::allows('move', [$task, TaskBoard::Backlog]),
            'reject' => $task->board === TaskBoard::Funnel && $undecided && $edit && $comment,
            'plan' => $task->board === TaskBoard::Backlog && $undecided && Gate::allows('move', [$task, TaskBoard::Tasks]),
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

    /** " na <sprint>" da task gerada em Tarefas pelo planejamento (a última criada até o passo), ou vazio. */
    private function plannedSprintSuffix(TaskEvent $event): string
    {
        $planned = Task::withTrashed()->where('demand_id', $event->task_id)->where('board', TaskBoard::Tasks->value)
            ->where('created_at', '<=', $event->occurred_at)->latest('created_at')->latest('id')->first();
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
            'moveTargets' => collect(TaskBoard::cases())
                ->filter(fn (TaskBoard $board): bool => $board !== $task->board && Gate::allows('move', [$task, $board]))
                ->map(fn (TaskBoard $board): array => ['value' => $board->value, 'label' => $board->label()])->values()->all(),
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
