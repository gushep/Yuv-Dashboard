<?php

namespace App\Services;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Support\SprintRules;
use App\Support\TaskStatuses;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regras do fluxo da task num quadro único. Desde 15/12/2026 a task não é mais copiada de um quadro para outro: a
 * própria task muda de etapa. A etapa fica guardada em `tasks.board` (funil = demanda, backlog = backlog, tarefas =
 * execução), escondida das telas, para os indicadores, a Visão 360°, o MCP e o histórico das sprints continuarem lendo
 * do mesmo jeito (a task passa a existir nas sprints quando entra em execução, pelo evento `board`).
 *
 * Fluxo dos 12 status (16/12/2026): toda solicitação entra pela Triagem (Novo, Em análise) e segue para Produto ou
 * Sustentação.
 *
 * - Aprovar (Produto): a própria demanda vai para a etapa backlog com o status "Roadmap".
 * - Recusar: status "Cancelado" e o motivo como comentário; a task continua na etapa demanda.
 * - Encaminhar para Sustentação: tipo "Suporte", status "A fazer", na sprint atual e na etapa execução.
 * - Levar para execução ("Gerar task"): a própria task vai para a etapa execução, "A fazer" com sprint, senão "Backlog".
 * - Quem leva o card do Backlog para a sprint é o Planning Poker (PlanningService::closeTable); a ação "Planejar" saiu.
 * - Card numa sprint só fica com um dos 6 status de sprint: sair deles tira o card da sprint (leaveSprints).
 *
 * Os status são os oficiais (TaskStatuses), escritos como estão no catálogo quando ele tem o equivalente (sem diferenciar
 * acento e maiúsculas). Em todos os casos o passo entra no histórico da task no campo "flow" (approved, rejected,
 * support).
 */
class TaskFlow
{
    /** Campo do histórico com os passos do fluxo. */
    public const EVENT_FIELD = 'flow';

    /** Campos de opção que acompanham a task na troca de etapa pelo rótulo equivalente da etapa de destino. */
    private const LABEL_FIELDS = ['type', 'priority', 'planned'];

    /** Status fora da sprint => etapa para onde o card volta ao sair da sprint. */
    private const STATUS_BOARDS = [
        TaskStatuses::NEW => TaskBoard::Funnel, TaskStatuses::IN_ANALYSIS => TaskBoard::Funnel, TaskStatuses::AWAITING_INFO => TaskBoard::Funnel,
        TaskStatuses::ROADMAP => TaskBoard::Backlog, TaskStatuses::PRIORITIZED => TaskBoard::Backlog, TaskStatuses::BACKLOG => TaskBoard::Backlog,
    ];

    public function __construct(private TaskCommentService $comments) {}

    /**
     * Aprova a demanda (Produto): ela mesma vai para a etapa backlog com o status "Roadmap".
     *
     * @throws ValidationException task fora da etapa demanda ou já decidida
     */
    public function approve(Task $demand, User $actor): Task
    {
        $this->expectBoard($demand, TaskBoard::Funnel, 'Só demandas ainda não aprovadas podem ser aprovadas.');
        $this->expectUndecided($demand);

        return DB::transaction(function () use ($demand, $actor): Task {
            $this->moveTo($demand, TaskBoard::Backlog, ['status' => $this->statusLabel(TaskStatuses::ROADMAP)]);
            $demand->recordEvent(self::EVENT_FIELD, null, 'approved', $actor);

            return $demand;
        });
    }

    /**
     * Recusa a demanda: status "Cancelado" e o motivo como comentário.
     *
     * @throws ValidationException task fora da etapa demanda ou já decidida
     */
    public function reject(Task $demand, User $actor, string $reason): Task
    {
        $this->expectBoard($demand, TaskBoard::Funnel, 'Só demandas ainda não aprovadas podem ser recusadas.');
        $this->expectUndecided($demand);
        DB::transaction(function () use ($demand, $actor): void {
            $status = $this->statusLabel(TaskStatuses::CANCELED);
            if ($status !== $demand->status) {
                $demand->update(['status' => $status]);
            }
            $demand->recordEvent(self::EVENT_FIELD, null, 'rejected', $actor);
        });
        $this->comments->create($demand, $actor, 'Demanda recusada. Motivo: '.trim($reason));

        return $demand;
    }

    /**
     * Encaminha a solicitação da Triagem para a Sustentação: tipo "Suporte", status "A fazer", na sprint atual (sem
     * sprint aberta hoje, fica sem sprint) e na etapa execução, como o ticket do botão Novo Ticket.
     *
     * @throws ValidationException task fora da Triagem ou já em execução
     */
    public function forwardToSupport(Task $task, User $actor): Task
    {
        if (! self::inTriage($task)) {
            throw ValidationException::withMessages(['task' => 'Só solicitações na Triagem (Novo ou Em análise) vão para a Sustentação.']);
        }
        $type = $this->targetLabel('type', TaskBoard::Tasks, SupportTicketService::TYPE) ?? SupportTicketService::TYPE;

        return DB::transaction(function () use ($task, $actor, $type): Task {
            if ($type !== $task->type) {
                $task->update(['type' => $type]);
            }
            $this->toExecution($task, null, Sprint::current(), $actor, $this->statusLabel(TaskStatuses::TO_DO));
            $task->recordEvent(self::EVENT_FIELD, null, 'support', $actor);

            return $task;
        });
    }

    /** Se a task está na Triagem (Novo ou Em análise) e ainda fora da execução: pode ir para a Sustentação. */
    public static function inTriage(Task $task): bool
    {
        return $task->board !== TaskBoard::Tasks && in_array(TaskStatuses::canonical($task->status), TaskStatuses::TRIAGE, true);
    }

    /**
     * Leva a task da etapa demanda ou backlog para a execução ("Gerar task", "Levar para execução"). Com sprint, entra
     * nela como "A fazer"; sem sprint, como "Backlog" (fica na mão do Planning Poker). O status informado vale no lugar do
     * padrão e precisa existir no catálogo.
     *
     * @throws ValidationException task já em execução, sprint concluída ou status inexistente
     */
    public function toExecution(Task $task, ?string $status = null, ?Sprint $sprint = null, ?User $actor = null, ?string $defaultStatus = null): Task
    {
        if ($task->board === TaskBoard::Tasks) {
            throw ValidationException::withMessages(['task' => 'Esta task já está em execução.']);
        }
        if ($sprint?->completed_at !== null) {
            throw ValidationException::withMessages(['sprint_id' => 'A sprint escolhida já foi concluída.']);
        }
        if (filled($status)) {
            $this->expectTasksStatus($status);
        } else {
            $status = $defaultStatus ?? $this->statusLabel($sprint !== null ? TaskStatuses::TO_DO : TaskStatuses::BACKLOG);
        }
        if ($sprint !== null && ! TaskStatuses::allowedInSprint($status)) {
            $status = $this->statusLabel(TaskStatuses::TO_DO);
        }
        DB::transaction(function () use ($task, $status, $sprint, $actor): void {
            $this->moveTo($task, TaskBoard::Tasks, ['status' => $status]);
            if ($sprint !== null) {
                $current = $task->sprints()->pluck('sprints.id')->map(fn (mixed $id): int => (int) $id)->all();
                $task->syncSprints(array_values(array_unique([...$current, (int) $sprint->getKey()])), $actor);
            }
        });

        return $task;
    }

    /**
     * Etapa para onde o card volta ao sair da sprint pelo status: Triagem e "Aguardando informações" → demanda;
     * Roadmap, Priorizado e Backlog → backlog; os 6 de sprint → execução. Status desconhecido: null (a etapa fica).
     */
    public static function boardForStatus(?string $status): ?TaskBoard
    {
        $canonical = TaskStatuses::canonical($status);
        if ($canonical === null) {
            return null;
        }

        return self::STATUS_BOARDS[$canonical] ?? TaskBoard::Tasks;
    }

    /**
     * Nomes das sprints ("Sprint 22" quando a sprint não tem nome), em ordem de número.
     *
     * @param  list<int>  $sprintIds
     * @return list<string>
     */
    public static function sprintNames(array $sprintIds): array
    {
        if ($sprintIds === []) {
            return [];
        }

        return Sprint::query()->whereKey($sprintIds)->orderBy('number')->get(['id', 'number', 'name'])
            ->map(fn (Sprint $sprint): string => filled($sprint->name) ? (string) $sprint->name : "Sprint {$sprint->number}")->values()->all();
    }

    /**
     * Depois que o card saiu das sprints ao mudar para um status de fora da sprint (já gravado): volta para a etapa do
     * status e registra a movimentação nos comentários da task, assinada por quem mudou.
     *
     * @param  list<string>  $sprints  nomes das sprints de que o card saiu
     */
    public function afterLeavingSprints(Task $task, array $sprints, User $actor): void
    {
        $board = self::boardForStatus($task->status);
        if ($board !== null && $board !== $task->board) {
            $this->moveTo($task, $board, []);
        }
        $where = count($sprints) === 1 ? "da {$sprints[0]}" : 'das sprints '.implode(', ', $sprints);
        $this->comments->create($task, $actor, "Saiu {$where} ao mudar o status para ".(filled($task->status) ? $task->status : 'vazio').'.');
    }

    /**
     * Leva para a etapa execução o card que entrou numa sprint (sem trocar mais nada além dos rótulos equivalentes).
     */
    public function enterExecution(Task $task): void
    {
        if ($task->board !== TaskBoard::Tasks) {
            $this->moveTo($task, TaskBoard::Tasks, []);
        }
    }

    /**
     * Status oficial escrito como está no catálogo (sem diferenciar acento e maiúsculas); sem equivalente, o oficial.
     */
    public function statusLabel(string $official): string
    {
        return collect(TaskFieldOption::labels('status'))->pluck('label')
            ->first(fn (string $label): bool => SprintRules::normalize($label) === SprintRules::normalize($official)) ?? $official;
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
     * Decisão já tomada na etapa demanda: "approved" ou "rejected" (aprovada também quando é uma demanda antiga que já
     * tem cópia no Backlog); null quando ainda falta decidir ou a task está fora da etapa demanda.
     */
    public function decision(Task $task): ?string
    {
        if ($task->board !== TaskBoard::Funnel) {
            return null;
        }
        $attributes = $task->getAttributes();
        $hasBacklogItem = array_key_exists('derived_backlog_exists', $attributes)
            ? (bool) $attributes['derived_backlog_exists']
            : $task->derived()->where('board', TaskBoard::Backlog->value)->exists();
        if ($hasBacklogItem) {
            return 'approved';
        }
        $step = array_key_exists('flow_last_step', $attributes)
            ? (is_string($attributes['flow_last_step']) ? json_decode($attributes['flow_last_step'], true) : null)
            : $task->events()->where('field', self::EVENT_FIELD)->reorder()->latest('occurred_at')->latest('id')->value('to_value');

        return in_array($step, ['approved', 'rejected'], true) ? $step : null;
    }

    /**
     * @throws ValidationException a demanda já foi aprovada ou recusada
     */
    private function expectUndecided(Task $task): void
    {
        $message = match ($this->decision($task)) {
            'approved' => 'Esta demanda já foi aprovada.',
            'rejected' => 'Esta demanda já foi recusada.',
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
