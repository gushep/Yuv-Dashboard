<?php

namespace App\Services;

use App\Models\DailyAction;
use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\MondayItemComment;
use App\Models\RetrospectiveAction;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskEvent;
use App\Models\User;
use App\Notifications\DailyDigestNotification;
use App\Notifications\TaskActivityNotification;
use App\Observers\TaskObserver;
use App\Support\NotificationPreferences;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Monta o resumo diário de cada pessoa: mudanças de status (anterior → novo), outras alterações, comentários e as ações
 * da Daily e da Retro do período (o dia útil anterior; na segunda, de sexta a domingo). Ignora o que a própria pessoa fez.
 * As mudanças vêm do log do Monday (quadro Tarefas, quando a integração está configurada) e do histórico próprio das
 * tasks do Metrics; uma task própria coberta pelo Monday entra só uma vez, pelo Monday (ver ownActivity).
 *
 * @phpstan-import-type Digest from DailyDigestNotification
 *
 * @phpstan-type OwnActivity array{events: Collection<int, TaskEvent>, comments: Collection<int, TaskComment>, involved: array<int, list<int>>, names: array<int, string>}
 */
class DailyDigestBuilder
{
    private const MAX_CHANGES = 30;

    public function __construct(
        private MondayService $monday,
        private TaskChangeReader $reader,
        private TaskNotifier $notifier,
        private TaskInvolvement $involvement,
        private OwnTaskChangeReader $ownReader,
        private OwnTaskInvolvement $ownInvolvement,
    ) {}

    /**
     * Período coberto pelo resumo enviado no dia informado.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function period(Carbon $today): array
    {
        $end = $today->copy()->timezone(NotificationPreferences::TIMEZONE)->startOfDay();
        $start = $end->copy()->subDays($end->isMonday() ? 3 : 1);

        return [$start, $end];
    }

    /**
     * Resumos das pessoas informadas no período; quem não teve nada no período fica sem resumo (null).
     *
     * @param  Collection<int, User>  $users
     * @param  array{rows?: list<array<string, mixed>>, unassignedSupport?: list<array<string, mixed>>}  $snapshot
     * @return array<int, Digest|null> por id da pessoa
     */
    public function build(?MondayConnection $connection, Collection $users, Carbon $start, Carbon $end, array $snapshot): array
    {
        $columns = [];
        $events = new Collection;
        $comments = new Collection;
        $involvement = [];
        $names = [];
        if ($connection !== null && $connection->board_id !== '' && filled($connection->token)) {
            $token = (string) $connection->token;
            $columns = $this->reader->columns($connection);
            $events = $this->reader->events($connection)->where('occurred_at', '>=', $start->copy()->utc())->where('occurred_at', '<', $end->copy()->utc())
                ->orderBy('occurred_at')->orderBy('id')->get();
            $comments = MondayItemComment::query()->where('board_id', (string) $connection->board_id)
                ->where('posted_at', '>=', $start->copy()->utc())->where('posted_at', '<', $end->copy()->utc())->orderBy('posted_at')->get();
            $itemIds = array_values(array_unique(array_map('strval', [...$events->pluck('item_id')->all(), ...$comments->pluck('item_id')->all()])));
            $involvement = $this->involvement->resolve($token, $itemIds);
            $names = $this->names($token, $events);
        }
        $items = $this->notifier->items($snapshot);
        $own = $this->ownActivity($start, $end);

        $digests = [];
        foreach ($users as $user) {
            $digests[$user->getKey()] = $this->forUser($user, $columns, $events, $comments, $involvement, $names, $items, $start, $end, $own);
        }

        return $digests;
    }

    /**
     * Mudanças e comentários das tasks próprias do Metrics no período, pelo histórico (task_events, origens metrics,
     * form e automation). Ficam de fora as tasks cobertas pelo log do Monday (card do quadro Tarefas com o espelho
     * ligado, OwnTaskChangeReader::coveredByMonday), que já entram acima pelas mudanças do Monday: assim nada sai em dobro.
     *
     * @return OwnActivity
     */
    private function ownActivity(Carbon $start, Carbon $end): array
    {
        $from = $start->copy()->utc();
        $until = $end->copy()->utc();
        // Os campos preenchidos pela automação acompanham a mudança de uma pessoa e ficam de fora do resumo.
        $events = TaskEvent::query()->with('task')->whereIn('source', array_diff(OwnTaskChangeReader::SOURCES, [TaskObserver::AUTOMATION_SOURCE]))
            ->where('occurred_at', '>=', $from)->where('occurred_at', '<', $until)->orderBy('occurred_at')->orderBy('id')->get()
            ->filter(fn (TaskEvent $event): bool => $event->task !== null && $this->ownReader->notifiable($event) && ! OwnTaskChangeReader::coveredByMonday($event->task))->values();
        $comments = TaskComment::query()->with(['task' => fn ($query) => $query->withTrashed(), 'user:id,name'])
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (TaskComment $comment): bool => $comment->task !== null && ! OwnTaskChangeReader::coveredByMonday($comment->task))->values();

        $involved = [];
        foreach ([...$events->pluck('task')->all(), ...$comments->pluck('task')->all()] as $task) {
            $involved[$task->getKey()] ??= $this->ownInvolvement->userIds($task);
        }
        $names = User::query()->whereKey($this->ownReader->peopleIds($events))->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();

        return ['events' => $events, 'comments' => $comments, 'involved' => $involved, 'names' => $names];
    }

    /**
     * @param  array<string, string>  $columns
     * @param  Collection<int, MondayActivityEvent>  $events
     * @param  Collection<int, MondayItemComment>  $comments
     * @param  array<string, array{monday: list<string>, users: list<int>}>  $involvement
     * @param  array<string, string>  $names
     * @param  array<string, array{name: string, url: string, details: string}>  $items
     * @param  OwnActivity  $own
     * @return Digest|null
     */
    private function forUser(User $user, array $columns, Collection $events, Collection $comments, array $involvement, array $names, array $items, Carbon $start, Carbon $end, array $own): ?array
    {
        $preferences = $user->notificationPreferences();
        $mondayId = (string) $user->monday_user_id;
        $inScope = fn (string $itemId): bool => $preferences->emailsAllTasks() || TaskInvolvement::involves($involvement[$itemId] ?? [], $user);
        $status = [];
        $changes = [];
        foreach ($events as $event) {
            $key = $columns[(string) $event->column_id] ?? null;
            if ($key === null || ! $inScope((string) $event->item_id) || ! $preferences->covers($event->occurred_at)
                || ($mondayId !== '' && (string) $event->user_id === $mondayId)) {
                continue;
            }
            $change = $this->reader->change($event, $key, $names, $items[(string) $event->item_id] ?? ['name' => '', 'url' => '']);
            $at = $event->occurred_at->copy()->timezone(NotificationPreferences::TIMEZONE)->format('d/m H:i');
            if ($key === 'Status' && $preferences->wantsEvent('status')) {
                $previous = $status[$change['item_id']] ?? null;
                $status[$change['item_id']] = [
                    'item_name' => $change['item_name'], 'item_url' => $change['item_url'],
                    'from' => $previous['from'] ?? $change['from'], 'to' => $change['to'],
                    'actor' => $change['actor'], 'at' => $at, 'count' => ($previous['count'] ?? 0) + 1,
                ];
            } elseif ($key !== 'Status' && $preferences->wantsEvent('changes') && count($changes) < self::MAX_CHANGES) {
                $changes[] = ['item_name' => $change['item_name'], 'item_url' => $change['item_url'], 'field' => $change['field'], 'from' => $change['from'], 'to' => $change['to'], 'actor' => $change['actor']];
            }
        }

        $userId = (int) $user->getKey();
        $ownInScope = fn (Task $task): bool => ($preferences->emailsAllTasks() || in_array($userId, $own['involved'][$task->getKey()] ?? [], true)) && $user->can('view', $task);
        foreach ($own['events'] as $event) {
            if ((int) $event->user_id === $userId || ! $preferences->covers($event->occurred_at) || ! $ownInScope($event->task)) {
                continue;
            }
            $change = $this->ownReader->change($event, $event->task, $own['names']);
            $at = $event->occurred_at->copy()->timezone(NotificationPreferences::TIMEZONE)->format('d/m H:i');
            $key = 'task:'.$event->task_id;
            if ($change['kind'] === 'status' && $preferences->wantsEvent('status')) {
                $previous = $status[$key] ?? null;
                $status[$key] = [
                    'item_name' => $change['item_name'], 'item_url' => $change['item_url'],
                    'from' => $previous['from'] ?? $change['from'], 'to' => $change['to'],
                    'actor' => $change['actor'], 'at' => $at, 'count' => ($previous['count'] ?? 0) + 1,
                ];
            } elseif ($change['kind'] !== 'status' && $preferences->wantsEvent('changes') && count($changes) < self::MAX_CHANGES) {
                $field = in_array($change['kind'], ['moved', 'change'], true) ? $change['field'] : TaskActivityNotification::title($change);
                $changes[] = ['item_name' => $change['item_name'], 'item_url' => $change['item_url'], 'field' => $field, 'from' => $change['from'], 'to' => $change['to'], 'actor' => $change['actor']];
            }
        }

        $commentRows = [];
        if ($preferences->wantsEvent('comments')) {
            foreach ($comments as $comment) {
                $mine = $comment->creator_id === null
                    ? mb_strtolower((string) $comment->author_name) === mb_strtolower((string) $user->name)
                    : $mondayId !== '' && $comment->creator_id === $mondayId;
                if ($mine || ! $inScope((string) $comment->item_id) || ! $preferences->covers($comment->posted_at)) {
                    continue;
                }
                $item = $items[(string) $comment->item_id] ?? ['name' => 'Task '.$comment->item_id, 'url' => TaskChangeReader::itemLink((string) $comment->item_id)];
                $row = $commentRows[$comment->item_id] ?? ['item_name' => $item['name'] !== '' ? $item['name'] : 'Task '.$comment->item_id, 'item_url' => $item['url'], 'count' => 0, 'authors' => []];
                $row['count']++;
                if (filled($comment->author_name)) {
                    $row['authors'][$comment->author_name] = true;
                }
                $commentRows[$comment->item_id] = $row;
            }
            foreach ($own['comments'] as $comment) {
                if ((int) $comment->user_id === $userId || ! $preferences->covers($comment->created_at) || ! $ownInScope($comment->task)) {
                    continue;
                }
                $key = 'task:'.$comment->task_id;
                $row = $commentRows[$key] ?? ['item_name' => filled($comment->task->name) ? (string) $comment->task->name : 'Task '.$comment->task_id, 'item_url' => OwnTaskChangeReader::taskLink((int) $comment->task_id), 'count' => 0, 'authors' => []];
                $row['count']++;
                $row['authors'][$comment->authorName()] = true;
                $commentRows[$key] = $row;
            }
        }
        $commentRows = array_values(array_map(fn (array $row): array => [...$row, 'authors' => implode(', ', array_keys($row['authors']))], $commentRows));

        $actions = $preferences->wantsEvent('ceremonies') ? $this->actions($user, $start, $end) : [];
        if ($status === [] && $changes === [] && $commentRows === [] && $actions === []) {
            return null;
        }

        return [
            'period' => $this->periodLabel($start, $end),
            'scopeAll' => $preferences->emailsAllTasks(),
            'hourLabel' => sprintf('%02d:00', $preferences->digestHour),
            'status' => array_values($status),
            'changes' => $changes,
            'comments' => $commentRows,
            'actions' => $actions,
        ];
    }

    /**
     * Ações da Daily e da Retro da pessoa: novas e concluídas por outra pessoa no período, e as da Retro que vencem hoje
     * ou estão atrasadas.
     *
     * @return list<array{label: string, description: string, context: string, late: bool}>
     */
    private function actions(User $user, Carbon $start, Carbon $end): array
    {
        $rows = [];
        $daily = DailyAction::query()->with('daily')->where('responsible_id', $user->getKey())
            ->where(fn ($query) => $query->whereBetween('opened_at', [$start->copy()->utc(), $end->copy()->utc()])->orWhereBetween('closed_at', [$start->copy()->utc(), $end->copy()->utc()]))->get();
        foreach ($daily as $action) {
            $context = 'Daily'.($action->daily?->date ? ' de '.$action->daily->date->format('d/m') : '');
            if ($action->opened_at->between($start, $end) && $action->opened_by !== $user->getKey()) {
                $rows[] = ['label' => 'Nova', 'description' => (string) $action->description, 'context' => $context, 'late' => false];
            }
            if ($action->isDone() && $action->closed_at?->between($start, $end) && $action->closed_by !== $user->getKey()) {
                $rows[] = ['label' => 'Concluída', 'description' => (string) $action->description, 'context' => $context, 'late' => false];
            }
        }

        $today = $end->toDateString();
        $retro = RetrospectiveAction::query()->with('retrospective')->where('responsible_id', $user->getKey())
            ->where(fn ($query) => $query->whereBetween('created_at', [$start->copy()->utc(), $end->copy()->utc()])
                ->orWhereBetween('closed_at', [$start->copy()->utc(), $end->copy()->utc()])
                ->orWhere(fn ($open) => $open->where('status', RetrospectiveAction::OPEN)->whereDate('due_date', '<=', $today)))->get();
        foreach ($retro as $action) {
            $context = 'Retro da '.($action->retrospective?->sprint_name ?: 'Sprint '.$action->retrospective?->sprint);
            if ($action->created_at?->between($start, $end)) {
                $rows[] = ['label' => 'Nova', 'description' => (string) $action->description, 'context' => $context.($action->due_date ? ' · prazo '.$action->due_date->format('d/m') : ''), 'late' => false];
            }
            if (! $action->isOpen() && $action->closed_at?->between($start, $end) && $action->closed_by !== $user->getKey()) {
                $rows[] = ['label' => $action->status === RetrospectiveAction::DROPPED ? 'Descartada' : 'Concluída', 'description' => (string) $action->description, 'context' => $context, 'late' => false];
            }
            if ($action->isOpen() && $action->due_date !== null && $action->due_date->toDateString() <= $today) {
                $late = $action->due_date->toDateString() < $today;
                $rows[] = ['label' => $late ? 'Atrasada' : 'Vence hoje', 'description' => (string) $action->description, 'context' => $context, 'late' => $late];
            }
        }

        return $rows;
    }

    private function periodLabel(Carbon $start, Carbon $end): string
    {
        $last = $end->copy()->subDay();

        return $start->isSameDay($last) ? 'ontem ('.$start->format('d/m').')' : 'de '.$start->format('d/m').' a '.$last->format('d/m');
    }

    /**
     * @param  Collection<int, MondayActivityEvent>  $events
     * @return array<string, string>
     */
    private function names(string $token, Collection $events): array
    {
        $ids = [];
        foreach ($events as $event) {
            $ids[] = (string) $event->user_id;
            array_push($ids, ...$this->reader->people($event->value), ...$this->reader->people($event->previous_value));
        }
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : $this->monday->userNames($token, $ids);
    }
}
