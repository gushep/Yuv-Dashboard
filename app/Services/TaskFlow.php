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
 * Regras do fluxo demanda → backlog → execução num quadro único. Desde 15/12/2026 a task não é mais copiada de um quadro
 * para outro: a própria task muda de etapa. A etapa fica guardada em `tasks.board` (funil = demanda, backlog = backlog,
 * tarefas = execução), escondida das telas, para os indicadores, a Visão 360°, o MCP e o histórico das sprints
 * continuarem lendo do mesmo jeito (a task passa a existir nas sprints quando entra em execução, pelo evento `board`).
 *
 * - Aprovar (demanda → backlog): a própria demanda vai para a etapa backlog com o status de entrada do Backlog.
 * - Recusar (demanda): status de recusado na demanda e o motivo como comentário; a task continua na etapa demanda.
 * - Planejar (backlog → execução): a própria task vai para a etapa execução, já na sprint escolhida e como "Planejada".
 * - Levar para execução sem sprint ("Gerar task"): a própria task vai para a etapa execução, sem sprint.
 *
 * Status de recusado: o primeiro rótulo conhecido (REJECTED_STATUSES) que existe nas opções do Funil; sem opções
 * cadastradas o campo é livre e vale o primeiro da lista; com opções e nenhum equivalente, o status fica como está. Em
 * todos os casos o passo entra no histórico da task no campo "flow" (approved, rejected, planned).
 */
class TaskFlow
{
    /** Campo do histórico com os passos do fluxo. */
    public const EVENT_FIELD = 'flow';

    /** Rótulos aceitos, em ordem de preferência, para a demanda recusada no Funil ("Descontinuado" no Funil importado). */
    public const REJECTED_STATUSES = ['Recusado', 'Recusada', 'Reprovado', 'Reprovada', 'Descartado', 'Descontinuado', 'Cancelado'];

    /** Status da task que entra no Backlog quando o catálogo não tem opções cadastradas. */
    public const BACKLOG_STATUS = 'Backlog';

    /**
     * Status de entrada da task aprovada no Backlog, em ordem de preferência. "Falta Escopo" era o primeiro status do
     * Backlog antes do catálogo global de opções.
     */
    public const BACKLOG_ENTRY_STATUSES = ['Falta Escopo', 'Backlog'];

    /** Campos de opção que acompanham a task na troca de etapa pelo rótulo equivalente da etapa de destino. */
    private const LABEL_FIELDS = ['type', 'priority', 'planned'];

    public function __construct(private TaskCommentService $comments) {}

    /**
     * Aprova a demanda: ela mesma vai para a etapa backlog com o status de entrada do Backlog.
     *
     * @throws ValidationException task fora da etapa demanda ou já decidida
     */
    public function approve(Task $demand, User $actor): Task
    {
        $this->expectBoard($demand, TaskBoard::Funnel, 'Só demandas ainda não aprovadas podem ser aprovadas.');
        $this->expectUndecided($demand);

        return DB::transaction(function () use ($demand, $actor): Task {
            $this->moveTo($demand, TaskBoard::Backlog, ['status' => $this->backlogStatus()]);
            $demand->recordEvent(self::EVENT_FIELD, null, 'approved', $actor);

            return $demand;
        });
    }

    /**
     * Recusa a demanda: status de recusado e o motivo como comentário.
     *
     * @throws ValidationException task fora da etapa demanda ou já decidida
     */
    public function reject(Task $demand, User $actor, string $reason): Task
    {
        $this->expectBoard($demand, TaskBoard::Funnel, 'Só demandas ainda não aprovadas podem ser recusadas.');
        $this->expectUndecided($demand);
        DB::transaction(function () use ($demand, $actor): void {
            $status = $this->funnelStatus(self::REJECTED_STATUSES);
            if ($status !== null && $status !== $demand->status) {
                $demand->update(['status' => $status]);
            }
            $demand->recordEvent(self::EVENT_FIELD, null, 'rejected', $actor);
        });
        $this->comments->create($demand, $actor, 'Demanda recusada. Motivo: '.trim($reason));

        return $demand;
    }

    /**
     * Leva a task do backlog para a sprint: ela mesma vai para a etapa execução, ligada à sprint e como "Planejada".
     *
     * @throws ValidationException task fora da etapa backlog, sprint concluída ou status inexistente em Tarefas
     */
    public function plan(Task $backlogItem, Sprint $sprint, User $actor, ?string $status = null): Task
    {
        $this->expectBoard($backlogItem, TaskBoard::Backlog, 'Só itens do backlog entram na sprint pelo Planejar.');
        $this->expectUndecided($backlogItem);
        $status = filled($status) ? $status : $this->plannedStatus();
        if ($sprint->completed_at !== null) {
            throw ValidationException::withMessages(['sprint_id' => 'A sprint escolhida já foi concluída.']);
        }
        $this->expectTasksStatus($status);

        return DB::transaction(function () use ($backlogItem, $sprint, $actor, $status): Task {
            // Entrou pela planning: é sempre "Planejada", mesmo que a task dissesse outra coisa no backlog.
            $planned = PlannedLabel::planned(TaskBoard::Tasks);
            $this->moveTo($backlogItem, TaskBoard::Tasks, ['status' => $status, ...($planned !== null ? ['planned' => $planned] : [])]);
            $current = $backlogItem->sprints()->pluck('sprints.id')->map(fn (mixed $id): int => (int) $id)->all();
            $backlogItem->syncSprints(array_values(array_unique([...$current, (int) $sprint->getKey()])), $actor);
            $backlogItem->recordEvent(self::EVENT_FIELD, null, 'planned', $actor);

            return $backlogItem;
        });
    }

    /**
     * Leva a task da etapa demanda ou backlog direto para a execução, sem sprint ("Gerar task"): o mesmo que planejar,
     * sem a sprint e sem marcar "Planejada". Sem status informado, entra com o mesmo status do planejamento.
     *
     * @throws ValidationException task já em execução ou status inexistente em Tarefas
     */
    public function toExecution(Task $task, ?string $status = null): Task
    {
        if ($task->board === TaskBoard::Tasks) {
            throw ValidationException::withMessages(['task' => 'Esta task já está em execução.']);
        }
        $status = filled($status) ? $status : $this->plannedStatus();
        $this->expectTasksStatus($status);
        DB::transaction(fn () => $this->moveTo($task, TaskBoard::Tasks, ['status' => $status]));

        return $task;
    }

    /**
     * Troca a etapa da própria task (o histórico grava o evento `board`), no fim da etapa de destino. Tipo, prioridade
     * e planejada passam para o rótulo equivalente da etapa de destino, sem diferenciar acento nem maiúsculas (ex.:
     * "Critico" vira "Crítico"); sem equivalente, o valor fica como está.
     *
     * @param  array<string, mixed>  $changes
     */
    private function moveTo(Task $task, TaskBoard $target, array $changes): void
    {
        $labels = [];
        foreach (self::LABEL_FIELDS as $field) {
            $label = $this->targetLabel($field, $target, $task->getAttribute($field));
            if ($label !== null && $label !== $task->getAttribute($field)) {
                $labels[$field] = $label;
            }
        }
        $task->update([
            ...$labels,
            ...$changes,
            'board' => $target,
            'position' => (int) Task::withTrashed()->where('board', $target->value)->max('position') + 1,
        ]);
    }

    /**
     * Rótulo da etapa de destino equivalente ao valor (sem diferenciar acento e maiúsculas); sem opções no destino, o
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

    /**
     * Status da task que entra no Backlog: o primeiro de BACKLOG_ENTRY_STATUSES que existe nas opções (sem diferenciar
     * acento e maiúsculas), senão o primeiro das opções, ou "Backlog" quando o campo é livre.
     */
    public function backlogStatus(): string
    {
        $labels = array_column(TaskFieldOption::labels('status'), 'label');
        foreach (self::BACKLOG_ENTRY_STATUSES as $candidate) {
            $match = collect($labels)->first(fn (string $label): bool => SprintRules::normalize($label) === SprintRules::normalize($candidate));
            if ($match !== null) {
                return $match;
            }
        }

        return $labels[0] ?? self::BACKLOG_STATUS;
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
     * Prepara a consulta das listas para `decision` sem uma consulta por task: o último passo do fluxo e se a demanda
     * já tem uma cópia no Backlog (as aprovadas antes de 15/12/2026, quando o fluxo ainda copiava).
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
     * Decisão já tomada na etapa atual: "approved" ou "rejected" na etapa demanda (aprovada também quando é uma demanda
     * antiga que já tem cópia no Backlog) e "planned" na etapa backlog; null quando ainda falta decidir ou a task está
     * em execução. A demanda aprovada sai da etapa demanda, então na etapa backlog só conta o "planned".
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

    /**
     * @throws ValidationException status que não existe nas opções de Tarefas
     */
    private function expectTasksStatus(?string $status): void
    {
        if (! TaskFieldOption::allows('status', TaskBoard::Tasks, $status)) {
            throw ValidationException::withMessages(['status' => "O status \"{$status}\" não é uma opção válida."]);
        }
    }

    private function expectBoard(Task $task, TaskBoard $board, string $message): void
    {
        if ($task->board !== $board) {
            throw ValidationException::withMessages(['task' => $message]);
        }
    }
}
