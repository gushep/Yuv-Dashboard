<?php

namespace App\Services;

use App\Models\BoardAutomation;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAutomationRun;
use App\Models\TaskEvent;
use App\Models\User;
use App\Notifications\TaskActivityNotification;
use App\Observers\TaskObserver;
use App\Support\BoardAutomationCatalog;
use App\Support\SprintRules;
use App\TaskBoard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Motor das automações dos quadros (BoardAutomation): "quando o gatilho acontece numa task do quadro e as condições
 * batem, faça as ações", na ordem de posição das regras.
 *
 * Onde cada gatilho é avaliado:
 * - task criada, campo mudou, status mudou e task movida para o quadro: no próprio salvamento (TaskObserver, antes de
 *   gravar). Definir/limpar um campo que o salvamento não trouxe vai no mesmo salvamento, com a origem "automation" no
 *   histórico (é o caso das datas de início e de conclusão). Definir um campo que a pessoa acabou de mudar (ex.: status
 *   que leva a outro status) e as demais ações rodam logo depois, num salvamento próprio, depois do commit, para o
 *   histórico mostrar as duas mudanças e as gravações da própria requisição (responsáveis e sprints) não desfazerem
 *   o que a automação fez;
 * - pessoa atribuída, comentário criado e checklist concluído: pela linha nova do histórico (TaskEvent);
 * - data chegou: pelo comando diário metrics:board-automations-daily.
 *
 * Proteção contra laço: numa mesma cadeia (a mudança da pessoa e tudo o que as automações fizerem a partir dela) cada
 * regra roda no máximo uma vez por task, e as ações encadeadas param em {@see self::MAX_DEPTH} níveis (a execução que
 * passa do limite fica no registro como erro). Tudo o que as ações gravam entra no histórico com a origem
 * "automation" ({@see self::acting()}), que o espelho no Monday e os avisos já tratam: o espelho leva ao card e o aviso
 * não repete o campo que a automação preencheu junto com a mudança da pessoa.
 *
 * Gravações vindas do Monday (importação e convivência, MondayMirror::withoutMirroring) só recebem os campos do mesmo
 * salvamento, como antes das regras editáveis; as demais ações e os gatilhos do histórico não rodam, porque o Monday
 * já executou as automações de lá.
 */
class BoardAutomationEngine
{
    /** Níveis máximos de ações encadeadas numa cadeia. */
    public const MAX_DEPTH = 5;

    private static int $depth = 0;

    /** @var array<string, true> regra:task que já rodaram na cadeia atual */
    private static array $ran = [];

    /**
     * Ações que ficaram para depois do salvamento, por task.
     *
     * @var WeakMap<Task, list<array{rule: BoardAutomation, actor: ?User, actions: list<array<string, mixed>>}>>|null
     */
    private static ?WeakMap $pending = null;

    /**
     * Uma automação está executando ações agora (o histórico gravado nesse meio tempo tem a origem "automation").
     */
    public static function acting(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Antes de gravar a task: avalia os gatilhos do salvamento e preenche os campos que vão junto.
     *
     * @return list<string> campos preenchidos pelas automações neste salvamento
     */
    public function beforeSave(Task $task): array
    {
        if (self::$depth === 0) {
            self::$ran = [];
        }
        self::$pending ??= new WeakMap;
        unset(self::$pending[$task]);
        $creating = ! $task->exists;
        $touched = $this->touchedFields($task, $creating);
        $changes = $this->changes($task, $creating);
        $filled = [];
        $pending = [];
        foreach ($this->rules($task->board, BoardAutomationCatalog::MODEL_TRIGGERS) as $rule) {
            $key = $this->key($rule, $task);
            if (isset(self::$ran[$key]) || ! $this->modelTriggerMatches($rule->trigger, $changes, $creating) || ! $this->conditionsMatch($rule->conditions, $task)) {
                continue;
            }
            self::$ran[$key] = true;
            $later = [];
            foreach ($rule->actions as $action) {
                if (in_array($action['type'], BoardAutomationCatalog::FIELD_ACTIONS, true) && ! in_array($action['field'], $touched, true)) {
                    $this->applyField($task, $action);
                    $filled[] = (string) $action['field'];
                } else {
                    $later[] = $action;
                }
            }
            $changes = $this->changes($task, $creating);
            $pending[] = ['rule' => $rule, 'actor' => $this->currentUser(), 'actions' => $later];
        }
        if ($pending !== []) {
            self::$pending[$task] = $pending;
        }

        return array_values(array_unique($filled));
    }

    /**
     * Depois de gravar a task (e do histórico do salvamento): registra as regras que rodaram e agenda o resto das ações
     * para depois do commit.
     */
    public function afterSave(Task $task): void
    {
        if (self::$pending === null || ! isset(self::$pending[$task])) {
            return;
        }
        $items = self::$pending[$task];
        unset(self::$pending[$task]);
        if (MondayMirror::suppressed()) {
            return;
        }
        foreach ($items as $item) {
            if ($item['actions'] === []) {
                $this->log($item['rule'], $task, TaskAutomationRun::OK);

                continue;
            }
            $chain = self::$ran;
            DB::afterCommit(fn () => $this->execute($item['rule'], $task, $item['actor'], $item['actions'], $chain));
        }
    }

    /**
     * Linha nova do histórico: pessoa atribuída, comentário criado ou checklist concluído viram gatilho.
     */
    public function recordEvent(TaskEvent $event): void
    {
        $field = (string) $event->field;
        if (! in_array($field, ['assignees', 'comment', 'checklist'], true) || ! in_array((string) $event->source, OwnTaskChangeReader::SOURCES, true)) {
            return;
        }
        $task = $event->task;
        if ($task === null || $task->trashed()) {
            return;
        }
        $actor = $event->user_id === null ? $this->currentUser() : User::query()->find($event->user_id);
        if ($field === 'assignees') {
            $added = array_values(array_diff(array_map('intval', (array) $event->to_value), array_map('intval', (array) $event->from_value)));
            if ($added !== []) {
                $this->fire('assignee_added', $task, $actor, ['userIds' => $added]);
            }
        } elseif ($field === 'comment') {
            if ($event->from_value === null && $event->to_value !== null) {
                $this->fire('comment_created', $task, $actor);
            }
        } elseif (str_starts_with((string) $event->to_value, '[x] ') && str_starts_with((string) $event->from_value, '[ ] ')
            && $task->checklistItems()->exists() && ! $task->checklistItems()->where('done', false)->exists()) {
            $this->fire('checklist_completed', $task, $actor);
        }
    }

    /**
     * Gatilho que não vem do salvamento da task: roda as regras do quadro da task para ele.
     *
     * @param  array{userIds?: list<int>}  $context
     */
    public function fire(string $trigger, Task $task, ?User $actor, array $context = []): void
    {
        if (MondayMirror::suppressed()) {
            return;
        }
        if (self::$depth === 0) {
            self::$ran = [];
        }
        foreach ($this->rules($task->board, [$trigger]) as $rule) {
            $key = $this->key($rule, $task);
            if (isset(self::$ran[$key])) {
                continue;
            }
            $person = $rule->trigger['user_id'] ?? null;
            if ($trigger === 'assignee_added' && $person !== null && ! in_array((int) $person, $context['userIds'] ?? [], true)) {
                continue;
            }
            if (! $this->conditionsMatch($rule->conditions, $task)) {
                continue;
            }
            self::$ran[$key] = true;
            $this->execute($rule, $task, $actor, $rule->actions);
        }
    }

    /**
     * Regra "data chegou" para uma task do agendamento diário: confere as condições e executa.
     */
    public function runScheduled(BoardAutomation $rule, Task $task): bool
    {
        if (self::$depth === 0) {
            self::$ran = [];
        }
        if (! $this->conditionsMatch($rule->conditions, $task)) {
            return false;
        }
        self::$ran[$this->key($rule, $task)] = true;
        $this->execute($rule, $task, null, $rule->actions);

        return true;
    }

    /**
     * Executa as ações da regra: primeiro os campos (num salvamento só), depois as demais, na ordem. Erro numa ação
     * interrompe a regra e fica no registro; não desfaz a gravação de quem disparou.
     *
     * @param  list<array<string, mixed>>  $actions
     * @param  array<string, true>|null  $chain  regras que já rodaram na cadeia de origem (ações adiadas)
     */
    private function execute(BoardAutomation $rule, Task $task, ?User $actor, array $actions, ?array $chain = null): void
    {
        if (self::$depth >= self::MAX_DEPTH) {
            $this->log($rule, $task, TaskAutomationRun::ERROR, 'Limite de '.self::MAX_DEPTH.' automações encadeadas atingido: a regra não rodou, para evitar laço.');

            return;
        }
        if ($chain !== null) {
            self::$ran += $chain;
        }
        self::$depth++;
        try {
            $fields = array_values(array_filter($actions, fn (array $action): bool => in_array($action['type'], BoardAutomationCatalog::FIELD_ACTIONS, true)));
            foreach ($fields as $action) {
                $this->applyField($task, $action);
            }
            if ($fields !== [] && $task->isDirty()) {
                $task->save();
            }
            foreach ($actions as $action) {
                if (! in_array($action['type'], BoardAutomationCatalog::FIELD_ACTIONS, true)) {
                    $this->runAction($action, $task, $actor, $rule);
                }
            }
            $this->log($rule, $task, TaskAutomationRun::OK);
        } catch (Throwable $exception) {
            report($exception);
            $message = $exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode(' ') : $exception->getMessage();
            $this->log($rule, $task, TaskAutomationRun::ERROR, $message);
        } finally {
            self::$depth--;
        }
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function runAction(array $action, Task $task, ?User $actor, BoardAutomation $rule): void
    {
        match ($action['type']) {
            'assign' => $task->syncAssignees(array_values(array_unique([...$this->assigneeIds($task), ...$this->people($action, $actor)])), $actor),
            'unassign' => $task->syncAssignees(($action['all'] ?? false) ? [] : array_values(array_diff($this->assigneeIds($task), $this->people($action, $actor))), $actor),
            'move_board' => $this->move($task, TaskBoard::from((string) $action['board']), $action['status'] ?? null),
            // Relida do banco: a task recém-criada ainda não tem em memória os padrões das colunas (ex.: Bug produção).
            'derive' => app(TaskFlow::class)->derive($task->fresh() ?? $task, TaskBoard::from((string) $action['board']), $this->author($actor, $rule), filled($action['status'] ?? null) ? ['status' => $action['status']] : []),
            'add_current_sprint' => $this->addToCurrentSprint($task, $actor),
            'notify' => $this->notify($task, $rule, $action, $actor),
            'comment' => app(TaskCommentService::class)->create($task, $this->author($actor, $rule), (string) $action['text']),
            default => throw new RuntimeException("Ação desconhecida: {$action['type']}."),
        };
    }

    private function move(Task $task, TaskBoard $board, ?string $status): void
    {
        if ($task->board !== $board) {
            app(TaskService::class)->move($task, $board, $status, filled($status));
        }
    }

    private function addToCurrentSprint(Task $task, ?User $actor): void
    {
        $sprint = Sprint::current() ?? throw new RuntimeException('Nenhuma sprint em andamento para adicionar a task.');
        $current = $task->sprints()->pluck('sprints.id')->map(fn ($id): int => (int) $id)->all();
        if (! in_array((int) $sprint->getKey(), $current, true)) {
            $task->syncSprints([...$current, (int) $sprint->getKey()], $actor);
        }
    }

    /**
     * Aviso no sininho para as pessoas escolhidas, os responsáveis e/ou quem fez a mudança, se puderem ver a task.
     *
     * @param  array<string, mixed>  $action
     */
    private function notify(Task $task, BoardAutomation $rule, array $action, ?User $actor): void
    {
        $ids = $this->people($action, $actor);
        if ($action['assignees'] ?? false) {
            $ids = [...$ids, ...$this->assigneeIds($task)];
        }
        $change = [
            'kind' => 'automation',
            'item_id' => (string) $task->getKey(),
            'task_id' => (int) $task->getKey(),
            'item_name' => filled($task->name) ? (string) $task->name : 'Task '.$task->getKey(),
            'item_url' => OwnTaskChangeReader::taskLink((int) $task->getKey()),
            'field' => $rule->name,
            'from' => '',
            'to' => '',
            'text' => filled($action['message'] ?? null) ? (string) $action['message'] : 'Automação "'.$rule->name.'" do quadro '.$task->board->label().'.',
            'actor' => $actor?->name ?? '',
            'occurred_at' => now()->toIso8601String(),
        ];
        User::query()->whereKey(array_values(array_unique($ids)))->get()
            ->filter(fn (User $user): bool => $user->can('view', $task))
            ->each(fn (User $user) => $user->notify(new TaskActivityNotification($change)));
    }

    /**
     * Pessoas da ação: as escolhidas e, com "actor", quem fez a mudança.
     *
     * @param  array<string, mixed>  $action
     * @return list<int>
     */
    private function people(array $action, ?User $actor): array
    {
        $ids = array_map('intval', (array) ($action['users'] ?? []));
        if (($action['actor'] ?? false) && $actor !== null) {
            $ids[] = (int) $actor->getKey();
        }

        return User::query()->whereKey(array_values(array_unique($ids)))->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @return list<int>
     */
    private function assigneeIds(Task $task): array
    {
        return $task->assignees()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Autor das ações que precisam de alguém (comentário e task derivada): quem fez a mudança ou quem criou a regra. */
    private function author(?User $actor, BoardAutomation $rule): User
    {
        return $actor ?? $rule->creator ?? throw new RuntimeException('Sem autor: a mudança não tem pessoa logada e a regra não tem criador.');
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function applyField(Task $task, array $action): void
    {
        $field = (string) $action['field'];
        if ($action['type'] === 'clear_field') {
            if (! in_array($field, BoardAutomationCatalog::REQUIRED_FIELDS, true)) {
                $task->{$field} = null;
            }

            return;
        }
        $task->{$field} = self::typedValue($field, $action['value'] ?? null);
    }

    /**
     * Valor no tipo do campo: "@today" vira a data de hoje (São Paulo), sim/não, número, ou texto.
     */
    public static function typedValue(string $field, mixed $value): mixed
    {
        $type = BoardAutomationCatalog::FIELDS[$field]['type'] ?? 'text';
        if ($value === null || $value === '') {
            return $type === 'bool' ? false : null;
        }

        return match ($type) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'number' => (float) $value,
            'date' => $value === BoardAutomationCatalog::TODAY ? SprintRules::today() : substr((string) $value, 0, 10),
            default => (string) $value,
        };
    }

    /**
     * Campos que o salvamento em curso traz (da pessoa ou de quem gravou): na criação, os preenchidos.
     *
     * @return list<string>
     */
    private function touchedFields(Task $task, bool $creating): array
    {
        if (! $creating) {
            return array_keys($task->getDirty());
        }

        return array_keys(array_filter($task->getAttributes(), fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    /**
     * Campos que mudam neste salvamento, no formato do histórico: [antes, depois]. Na criação, os preenchidos.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function changes(Task $task, bool $creating): array
    {
        $changes = [];
        foreach ([...array_keys(BoardAutomationCatalog::FIELDS), 'board'] as $field) {
            $to = TaskObserver::plain($field, $task->getAttributes()[$field] ?? null);
            $from = $creating ? null : TaskObserver::plain($field, $task->getRawOriginal($field));
            if ($from !== $to && ! ($creating && ($to === null || $to === false))) {
                $changes[$field] = [$from, $to];
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $trigger
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     */
    private function modelTriggerMatches(array $trigger, array $changes, bool $creating): bool
    {
        $onCreate = (bool) ($trigger['on_create'] ?? false);

        return match ($trigger['type'] ?? null) {
            'task_created' => $creating,
            'moved_to_board' => ! $creating && isset($changes['board']),
            'status_changed' => isset($changes['status']) && (! $creating || $onCreate) && $this->statusIn($changes['status'][1], (array) ($trigger['to'] ?? [])),
            'field_changed' => isset($trigger['field'], $changes[$trigger['field']]) && (! $creating || $onCreate)
                && $this->expected((string) $trigger['field'], $changes[$trigger['field']][0], $trigger['from'] ?? null)
                && $this->expected((string) $trigger['field'], $changes[$trigger['field']][1], $trigger['to'] ?? null),
            default => false,
        };
    }

    /**
     * @param  list<string>  $statuses
     */
    private function statusIn(mixed $status, array $statuses): bool
    {
        if ($statuses === []) {
            return true;
        }
        $normalized = SprintRules::normalize((string) $status);

        return collect($statuses)->contains(fn (mixed $each): bool => SprintRules::normalize((string) $each) === $normalized);
    }

    /** Valor esperado no gatilho "campo mudou": sem valor, qualquer um serve. */
    private function expected(string $field, mixed $actual, mixed $expected): bool
    {
        return $expected === null || $expected === '' || $this->equals($field, $actual, $expected);
    }

    /**
     * @param  list<array<string, mixed>>  $conditions
     */
    private function conditionsMatch(array $conditions, Task $task): bool
    {
        foreach ($conditions as $condition) {
            $field = (string) ($condition['field'] ?? '');
            $actual = TaskObserver::plain($field, $task->getAttributes()[$field] ?? null);
            $empty = $actual === null || $actual === false;
            $expected = $condition['value'] ?? null;
            $matches = match ($condition['operator'] ?? null) {
                'empty' => $empty,
                'not_empty' => ! $empty,
                'equals' => $this->equals($field, $actual, $expected),
                'not_equals' => ! $this->equals($field, $actual, $expected),
                'contains' => ! $empty && filled($expected) && str_contains(SprintRules::normalize((string) $actual), SprintRules::normalize((string) $expected)),
                default => false,
            };
            if (! $matches) {
                return false;
            }
        }

        return true;
    }

    /** Compara no tipo do campo; textos e opções sem diferenciar acento nem maiúsculas. */
    private function equals(string $field, mixed $actual, mixed $expected): bool
    {
        $expected = self::typedValue($field, $expected);

        return match (BoardAutomationCatalog::FIELDS[$field]['type'] ?? 'text') {
            'bool' => (bool) $actual === $expected,
            'number' => $actual !== null && $expected !== null && abs((float) $actual - $expected) < 0.001,
            'date' => $actual !== null && $actual === $expected,
            default => $actual !== null && $expected !== null && SprintRules::normalize((string) $actual) === SprintRules::normalize((string) $expected),
        };
    }

    /**
     * Regras ligadas do quadro com um dos gatilhos, na ordem.
     *
     * @param  list<string>  $triggers
     * @return Collection<int, BoardAutomation>
     */
    private function rules(?TaskBoard $board, array $triggers): Collection
    {
        if ($board === null) {
            return collect();
        }

        return BoardAutomation::query()->where('board', $board->value)->where('enabled', true)->orderBy('position')->orderBy('id')->get()
            ->filter(fn (BoardAutomation $rule): bool => in_array($rule->trigger['type'] ?? null, $triggers, true))->values();
    }

    private function key(BoardAutomation $rule, Task $task): string
    {
        return $rule->getKey().':'.($task->getKey() ?? 'new'.spl_object_id($task));
    }

    private function currentUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    private function log(BoardAutomation $rule, ?Task $task, string $status, ?string $message = null): void
    {
        $now = now();
        TaskAutomationRun::query()->create([
            'automation_id' => $rule->getKey(),
            'task_id' => $task?->getKey(),
            'status' => $status,
            'message' => $message === null ? null : mb_strimwidth($message, 0, 500, '…'),
            'ran_at' => $now,
        ]);
        DB::table('board_automations')->where('id', $rule->getKey())->increment('runs_count', 1, ['last_run_at' => $now]);
    }
}
