<?php

namespace App\Services;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Support\PlannedLabel;
use App\Support\SprintRules;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regras do fluxo Funil → Backlog → Tarefas (sprint), como no Monday, onde a demanda aprovada vira um item do Backlog
 * conectado ao Funil e o item do Backlog vira a task da sprint em Tarefas:
 *
 * - Aprovar (Funil → Backlog): gera a task derivada no Backlog (demand_id = demanda) com o status de entrada do
 *   Backlog e marca a demanda do Funil com o status de aprovado. A demanda continua no Funil como registro da triagem.
 * - Recusar (Funil): status de recusado na demanda e o motivo como comentário.
 * - Planejar (Backlog → Tarefas): gera a task em Tarefas (demand_id = item do Backlog) já na sprint escolhida.
 *
 * Status de aprovado/recusado: o primeiro rótulo conhecido (APPROVED_STATUSES / REJECTED_STATUSES) que existe nas opções
 * do Funil; sem opções cadastradas o campo é livre e vale o primeiro da lista; com opções e nenhum equivalente, o status
 * fica como está. Em todos os casos o passo entra no histórico da demanda no campo "flow" (approved, rejected, planned).
 */
class TaskFlow
{
    /** Campo do histórico com os passos do fluxo. */
    public const EVENT_FIELD = 'flow';

    /**
     * Rótulos aceitos, em ordem de preferência, para a demanda aprovada no Funil. "Adicionado no backlog" é o rótulo do
     * Funil importado do Monday.
     */
    public const APPROVED_STATUSES = ['Aprovado', 'Aprovada', 'Adicionado no backlog', 'Adicionado ao backlog', 'Em backlog', 'Backlog'];

    /** Rótulos aceitos, em ordem de preferência, para a demanda recusada no Funil ("Descontinuado" no Funil importado). */
    public const REJECTED_STATUSES = ['Recusado', 'Recusada', 'Reprovado', 'Reprovada', 'Descartado', 'Descontinuado', 'Cancelado'];

    /** Status do item novo no Backlog quando o quadro não tem opções cadastradas. */
    public const BACKLOG_STATUS = 'Backlog';

    /** Campos da demanda levados para a task derivada (Backlog ou Tarefas). */
    public const COPIED_FROM_DEMAND = ['type', 'priority', 'planned', 'client', 'description', 'requirements', 'epic_id', 'estimate_hours', 'production_bug', 'new_feature'];

    public function __construct(private TaskCommentService $comments) {}

    /**
     * Aprova a demanda do Funil: cria o item no Backlog e marca a demanda como aprovada.
     *
     * @throws ValidationException task fora do Funil ou já aprovada
     */
    public function approve(Task $demand, User $actor): Task
    {
        $this->expectBoard($demand, TaskBoard::Funnel, 'Só demandas do Funil podem ser aprovadas.');
        $this->expectUndecided($demand);

        return DB::transaction(function () use ($demand, $actor): Task {
            $backlogItem = $this->derive($demand, TaskBoard::Backlog, $actor, ['status' => $this->backlogStatus()]);
            $this->markDemand($demand, self::APPROVED_STATUSES, 'approved', $actor);

            return $backlogItem;
        });
    }

    /**
     * Recusa a demanda do Funil: status de recusado e o motivo como comentário.
     *
     * @throws ValidationException task fora do Funil ou já aprovada
     */
    public function reject(Task $demand, User $actor, string $reason): Task
    {
        $this->expectBoard($demand, TaskBoard::Funnel, 'Só demandas do Funil podem ser recusadas.');
        $this->expectUndecided($demand);
        DB::transaction(fn () => $this->markDemand($demand, self::REJECTED_STATUSES, 'rejected', $actor));
        $this->comments->create($demand, $actor, 'Demanda recusada. Motivo: '.trim($reason));

        return $demand;
    }

    /**
     * Leva o item do Backlog para a sprint: cria a task em Tarefas ligada a ele e à sprint.
     *
     * @throws ValidationException task fora do Backlog, sprint concluída ou status inexistente em Tarefas
     */
    public function plan(Task $backlogItem, Sprint $sprint, User $actor, ?string $status = null): Task
    {
        $this->expectBoard($backlogItem, TaskBoard::Backlog, 'Só itens do Backlog entram na sprint.');
        $this->expectUndecided($backlogItem);
        $status = filled($status) ? $status : $this->plannedStatus();
        if ($sprint->completed_at !== null) {
            throw ValidationException::withMessages(['sprint_id' => 'A sprint escolhida já foi concluída.']);
        }
        if (! TaskFieldOption::allows('status', TaskBoard::Tasks, $status)) {
            throw ValidationException::withMessages(['status' => "O status \"{$status}\" não existe no quadro ".TaskBoard::Tasks->label().'.']);
        }

        return DB::transaction(function () use ($backlogItem, $sprint, $actor, $status): Task {
            // Entrou pela planning: é sempre "Planejada", mesmo que o item do Backlog diga outra coisa.
            $planned = PlannedLabel::planned(TaskBoard::Tasks);
            $task = $this->derive($backlogItem, TaskBoard::Tasks, $actor, ['status' => $status, ...($planned !== null ? ['planned' => $planned] : [])]);
            $task->syncSprints([(int) $sprint->getKey()], $actor);
            $backlogItem->recordEvent(self::EVENT_FIELD, null, 'planned', $actor);

            return $task;
        });
    }

    /**
     * Task derivada da demanda no quadro de destino (demand_id = demanda). Tipo, prioridade e planejada só vão quando
     * existem nas opções do destino, comparando sem acento nem maiúsculas e gravando o rótulo como está no destino
     * (ex.: "Critico" no Funil vira "Crítico" no Backlog).
     *
     * @param  array<string, mixed>  $overrides
     */
    public function derive(Task $demand, TaskBoard $target, User $actor, array $overrides = []): Task
    {
        $copied = collect($demand->only(self::COPIED_FROM_DEMAND))
            ->map(fn (mixed $value, string $field): mixed => in_array($field, TaskFieldOption::FIELDS, true) ? $this->targetLabel($field, $target, $value) : $value)
            ->all();

        return Task::query()->create([
            ...$copied,
            'name' => $demand->name,
            'status' => null,
            ...$overrides,
            'board' => $target,
            'demand_id' => $demand->getKey(),
            'created_by' => $actor->getKey(),
            'position' => (int) Task::withTrashed()->where('board', $target->value)->max('position') + 1,
        ]);
    }

    /**
     * Rótulo do quadro de destino equivalente ao valor (sem diferenciar acento e maiúsculas); sem opções no destino, o
     * campo é livre e o valor vai como está; com opções e nenhum equivalente, nulo.
     */
    private function targetLabel(string $field, TaskBoard $target, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $labels = array_column(TaskFieldOption::labels($field, $target), 'label');
        if ($labels === [] || in_array((string) $value, $labels, true)) {
            return (string) $value;
        }

        return collect($labels)->first(fn (string $label): bool => SprintRules::normalize($label) === SprintRules::normalize((string) $value));
    }

    /** Status do item novo no Backlog: o primeiro das opções do quadro ou "Backlog" quando o campo é livre. */
    public function backlogStatus(): string
    {
        return TaskFieldOption::labels('status', TaskBoard::Backlog)[0]['label'] ?? self::BACKLOG_STATUS;
    }

    /**
     * Status da task planejada em Tarefas quando nenhum é enviado, no mesmo padrão do Novo Ticket (TaskIntake): o
     * rótulo "Backlog" das opções de Tarefas (sem diferenciar acento e maiúsculas); sem opções, "Backlog"; com opções e
     * nenhum equivalente, sem status.
     */
    public function plannedStatus(): ?string
    {
        $labels = array_column(TaskFieldOption::labels('status', TaskBoard::Tasks), 'label');
        if ($labels === []) {
            return self::BACKLOG_STATUS;
        }

        return collect($labels)->first(fn (string $label): bool => SprintRules::normalize($label) === SprintRules::normalize(self::BACKLOG_STATUS));
    }

    /**
     * Status do Funil para o passo do fluxo, ou null quando as opções do Funil não têm um equivalente. A comparação não
     * diferencia acento nem maiúsculas e devolve o rótulo como está nas opções.
     *
     * @param  list<string>  $candidates
     */
    public function funnelStatus(array $candidates): ?string
    {
        $labels = array_column(TaskFieldOption::labels('status', TaskBoard::Funnel), 'label');
        if ($labels === []) {
            return $candidates[0];
        }
        $byNormalized = [];
        foreach ($labels as $label) {
            $byNormalized[SprintRules::normalize($label)] ??= $label;
        }
        foreach ($candidates as $candidate) {
            if (isset($byNormalized[SprintRules::normalize($candidate)])) {
                return $byNormalized[SprintRules::normalize($candidate)];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $candidates
     */
    private function markDemand(Task $demand, array $candidates, string $step, User $actor): void
    {
        $status = $this->funnelStatus($candidates);
        if ($status !== null && $status !== $demand->status) {
            $demand->update(['status' => $status]);
        }
        $demand->recordEvent(self::EVENT_FIELD, null, $step, $actor);
    }

    /**
     * Prepara a consulta das listas para `decision` sem uma consulta por task: o último passo do fluxo e se já há item
     * derivado no Backlog.
     *
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public static function withDecision(Builder $query): Builder
    {
        return $query
            ->withExists(['derived as derived_backlog_exists' => fn (Builder $derived) => $derived->where('board', TaskBoard::Backlog->value)])
            ->addSelect(['flow_last_step' => TaskEvent::query()->select('to_value')->whereColumn('task_events.task_id', 'tasks.id')
                ->where('field', self::EVENT_FIELD)->latest('occurred_at')->latest('id')->limit(1)]);
    }

    /**
     * Decisão já tomada no fluxo: "approved" ou "rejected" na demanda do Funil (aprovada também quando já tem item no
     * Backlog) e "planned" no item do Backlog; null quando ainda falta decidir ou a task é de Tarefas.
     */
    public function decision(Task $task): ?string
    {
        if ($task->board === TaskBoard::Tasks) {
            return null;
        }
        $attributes = $task->getAttributes();
        if ($task->board === TaskBoard::Funnel) {
            $hasBacklogItem = array_key_exists('derived_backlog_exists', $attributes)
                ? (bool) $attributes['derived_backlog_exists']
                : $task->derived()->where('board', TaskBoard::Backlog->value)->exists();
            if ($hasBacklogItem) {
                return 'approved';
            }
        }
        $step = array_key_exists('flow_last_step', $attributes)
            ? (is_string($attributes['flow_last_step']) ? json_decode($attributes['flow_last_step'], true) : null)
            : $task->events()->where('field', self::EVENT_FIELD)->reorder()->latest('occurred_at')->latest('id')->value('to_value');
        $allowed = $task->board === TaskBoard::Funnel ? ['approved', 'rejected'] : ['planned'];

        return in_array($step, $allowed, true) ? $step : null;
    }

    /**
     * @throws ValidationException a demanda já foi aprovada ou recusada, ou o item do Backlog já foi planejado
     */
    private function expectUndecided(Task $task): void
    {
        $message = match ($this->decision($task)) {
            'approved' => 'Esta demanda já foi aprovada.',
            'rejected' => 'Esta demanda já foi recusada.',
            'planned' => 'Este item já foi planejado em uma sprint.',
            default => null,
        };
        if ($message !== null) {
            throw ValidationException::withMessages(['task' => $message]);
        }
    }

    private function expectBoard(Task $task, TaskBoard $board, string $message): void
    {
        if ($task->board !== $board) {
            throw ValidationException::withMessages(['task' => $message]);
        }
    }
}
