<?php

namespace App\Services;

use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\MondayItemComment;
use App\Models\User;
use App\Notifications\TaskActivityNotification;
use App\Notifications\TaskChangesMail;
use App\Notifications\TaskCommentMail;
use App\Screen;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Avisa as pessoas sobre as mudanças nas tasks do quadro Tarefas, depois de cada monday:refresh (a cada 15 minutos).
 * No sininho vão as tasks em que a pessoa está envolvida (inscrita no card: responsável, quem criou ou comentou); por
 * e-mail, essas ou todas as tasks, conforme a preferência. Ninguém é avisado do que ele mesmo fez.
 *
 * @phpstan-import-type TaskChange from TaskActivityNotification
 */
class TaskNotifier
{
    /** Mudanças mais antigas que isso (ex.: aviso fora do ar por um tempo) são só marcadas, sem aviso. */
    private const MAX_AGE_HOURS = 2;

    public function __construct(private MondayService $monday, private TaskChangeReader $reader, private TaskInvolvement $involvement) {}

    /**
     * @param  array{rows?: list<array<string, mixed>>, unassignedSupport?: list<array<string, mixed>>}  $snapshot  cards atuais do quadro
     * @return array{platform: int, emails: int}
     */
    public function run(MondayConnection $connection, array $snapshot): array
    {
        $token = (string) $connection->token;
        $columns = $this->reader->columns($connection);
        $this->importComments($connection);

        $events = $this->reader->events($connection)->whereNull('user_notified_at')->orderBy('occurred_at')->orderBy('id')->get();
        $comments = MondayItemComment::query()->where('board_id', (string) $connection->board_id)->whereNull('notified_at')->orderBy('posted_at')->get();
        $stale = now()->subHours(self::MAX_AGE_HOURS);
        [$events, $oldEvents] = $events->partition(fn (MondayActivityEvent $event): bool => $event->occurred_at->greaterThanOrEqualTo($stale));
        [$comments, $oldComments] = $comments->partition(fn (MondayItemComment $comment): bool => $comment->posted_at->greaterThanOrEqualTo($stale));
        $this->markEvents($oldEvents);
        $this->markComments($oldComments);

        $users = User::query()->get()->filter(fn (User $user): bool => $user->notificationPreferences()->enabled);
        if ($users->isEmpty() || ($events->isEmpty() && $comments->isEmpty())) {
            $this->markEvents($events);
            $this->markComments($comments);

            return ['platform' => 0, 'emails' => 0];
        }

        try {
            $itemIds = [...$events->pluck('item_id')->all(), ...$comments->pluck('item_id')->all()];
            $involvement = $this->involvement->resolve($token, $itemIds);
            $names = $this->names($token, $events);
        } catch (ConnectionException|RuntimeException $exception) {
            // Sem saber quem está envolvido, as mudanças ficam para a próxima rodada.
            Log::warning('Notificações das tasks adiadas: falha ao consultar o Monday.', ['error' => $exception->getMessage()]);

            return ['platform' => 0, 'emails' => 0];
        }

        $items = $this->items($snapshot);
        $changes = [];
        foreach ($events as $event) {
            $key = $columns[(string) $event->column_id] ?? null;
            if ($key === null) {
                continue;
            }
            $change = $this->reader->change($event, $key, $names, $items[(string) $event->item_id] ?? ['name' => '', 'url' => '']);
            $assigned = $key === 'Responsavel' ? array_values(array_diff($this->reader->people($event->value), $this->reader->people($event->previous_value))) : [];
            $changes[] = ['change' => $change, 'actor' => ['mondayId' => (string) $event->user_id, 'name' => null], 'assigned' => $assigned, 'at' => $event->occurred_at];
        }
        foreach ($comments as $comment) {
            $change = $this->reader->commentChange((string) $comment->item_id, (string) $comment->author_name, $comment->body, $comment->posted_at, $items[(string) $comment->item_id] ?? ['name' => '', 'url' => '']);
            $byMetrics = $comment->creator_id === null;
            $changes[] = ['change' => $change, 'actor' => ['mondayId' => $byMetrics ? '' : (string) $comment->creator_id, 'name' => $byMetrics ? (string) $comment->author_name : null], 'assigned' => [], 'at' => $comment->posted_at];
        }

        $sent = $this->deliver($users, $changes, $involvement, $items);
        $this->markEvents($events);
        $this->markComments($comments);

        return $sent;
    }

    /**
     * Copia os comentários novos do quadro. Na primeira rodada só entram os do último dia, para não avisar o histórico.
     */
    public function importComments(MondayConnection $connection): int
    {
        try {
            $updates = $this->monday->boardUpdates((string) $connection->token, (string) $connection->board_id);
        } catch (ConnectionException|RuntimeException $exception) {
            Log::warning('Falha ao copiar os comentários do Monday.', ['error' => $exception->getMessage()]);

            return 0;
        }
        $since = now()->subDay();
        $authors = [];
        $creatorIds = array_values(array_unique(array_filter(array_column($updates, 'creator_id'))));
        try {
            $authors = $this->monday->userNames((string) $connection->token, $creatorIds);
        } catch (ConnectionException|RuntimeException) {
            $authors = [];
        }
        $rows = [];
        foreach ($updates as $update) {
            $postedAt = Carbon::parse($update['created_at']);
            if ($postedAt->lessThan($since)) {
                continue;
            }
            $parsed = $this->reader->comment($update['body']);
            $rows[] = [
                'monday_update_id' => $update['id'],
                'board_id' => (string) $connection->board_id,
                'item_id' => $update['item_id'],
                // Publicado pelo Metrics: o criador no Monday é o dono do token, não quem escreveu.
                'creator_id' => $parsed['author'] === null ? $update['creator_id'] : null,
                'author_name' => $parsed['author'] ?? ($authors[(string) $update['creator_id']] ?? null),
                'body' => $parsed['body'],
                'mentions' => json_encode($update['mentions'] ?? []),
                'posted_at' => $postedAt->utc()->format('Y-m-d H:i:s'),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        return $rows === [] ? 0 : MondayItemComment::query()->insertOrIgnore($rows);
    }

    /**
     * @param  Collection<int, User>  $users
     * @param  list<array{change: TaskChange, actor: array{mondayId: string, name: ?string}, assigned: list<string>, at: Carbon}>  $changes
     * @param  array<string, array{monday: list<string>, users: list<int>}>  $involvement
     * @param  array<string, array{name: string, url: string, details: string}>  $items
     * @return array{platform: int, emails: int}
     */
    private function deliver(Collection $users, array $changes, array $involvement, array $items): array
    {
        $platform = 0;
        $emails = 0;
        foreach ($users as $user) {
            $preferences = $user->notificationPreferences();
            $mondayId = (string) $user->monday_user_id;
            $mail = [];
            foreach ($changes as $entry) {
                $change = $entry['change'];
                if (! $preferences->covers($entry['at']) || $this->isActor($user, $entry['actor'])) {
                    continue;
                }
                $involved = TaskInvolvement::involves($involvement[$change['item_id']] ?? [], $user);
                $assignedToMe = $mondayId !== '' && in_array($mondayId, $entry['assigned'], true);
                $event = match (true) {
                    $assignedToMe => 'assigned',
                    $change['kind'] === 'status' => 'status',
                    $change['kind'] === 'comment' => 'comments',
                    default => 'changes',
                };
                if (! $preferences->wantsEvent($event)) {
                    continue;
                }
                $notice = $assignedToMe ? [...$change, 'kind' => 'assigned'] : $change;
                if ($preferences->wantsPlatform() && ($involved || $assignedToMe) && $user->canAccessScreen(Screen::RawData)) {
                    $user->notify(new TaskActivityNotification($notice));
                    $platform++;
                }
                $inEmailScope = $involved || $assignedToMe || $preferences->emailsAllTasks();
                if (! $preferences->wantsEmail() || ! $inEmailScope) {
                    continue;
                }
                if ($change['kind'] === 'comment') {
                    if ($preferences->emailComments) {
                        $user->notify(new TaskCommentMail($change, $involved));
                        $emails++;
                    }
                } elseif ($preferences->wantsImmediateEmail()) {
                    $mail[$change['item_id']]['changes'][] = $notice;
                    $mail[$change['item_id']]['involved'] = ($mail[$change['item_id']]['involved'] ?? false) || $involved || $assignedToMe;
                }
            }
            foreach ($mail as $itemId => $group) {
                $item = $items[$itemId] ?? ['name' => $group['changes'][0]['item_name'], 'url' => $group['changes'][0]['item_url'], 'details' => ''];
                $user->notify(new TaskChangesMail(['id' => (string) $itemId, ...$item, 'name' => $group['changes'][0]['item_name']], $group['changes'], $group['involved']));
                $emails++;
            }
        }

        return ['platform' => $platform, 'emails' => $emails];
    }

    /**
     * Quem fez a mudança: pela pessoa do Monday vinculada ou, no comentário publicado pelo Metrics, pelo nome do autor.
     *
     * @param  array{mondayId: string, name: ?string}  $actor
     */
    private function isActor(User $user, array $actor): bool
    {
        if ($actor['name'] !== null) {
            return mb_strtolower(trim($actor['name'])) === mb_strtolower(trim((string) $user->name));
        }

        return filled($user->monday_user_id) && $actor['mondayId'] === (string) $user->monday_user_id;
    }

    /**
     * Nomes das pessoas do Monday citadas nas mudanças (quem mudou e os responsáveis).
     *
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

    /**
     * Nome, link e resumo de cada card do snapshot (um card em várias sprints aparece em várias linhas iguais).
     *
     * @param  array{rows?: list<array<string, mixed>>, unassignedSupport?: list<array<string, mixed>>}  $snapshot
     * @return array<string, array{name: string, url: string, details: string}>
     */
    public function items(array $snapshot): array
    {
        $items = [];
        foreach ([...$snapshot['unassignedSupport'] ?? [], ...$snapshot['rows'] ?? []] as $row) {
            $id = (string) ($row['Id'] ?? '');
            if ($id === '' || isset($items[$id])) {
                continue;
            }
            $details = array_filter([
                'Tarefas',
                filled($row['Sprint'] ?? null) ? 'Sprint '.$row['Sprint'] : null,
                $row['Tipo'] ?? null,
                filled($row['Prioridade'] ?? null) ? 'Prioridade '.$row['Prioridade'] : null,
            ], fn (mixed $part): bool => filled($part));
            $items[$id] = ['name' => (string) ($row['Nome'] ?? ''), 'url' => TaskChangeReader::itemLink($id), 'details' => implode(' · ', $details)];
        }

        return $items;
    }

    /**
     * @param  Collection<int, MondayActivityEvent>  $events
     */
    private function markEvents(Collection $events): void
    {
        if ($events->isNotEmpty()) {
            MondayActivityEvent::query()->whereKey($events->modelKeys())->update(['user_notified_at' => now()]);
        }
    }

    /**
     * @param  Collection<int, MondayItemComment>  $comments
     */
    private function markComments(Collection $comments): void
    {
        if ($comments->isNotEmpty()) {
            MondayItemComment::query()->whereKey($comments->modelKeys())->update(['notified_at' => now()]);
        }
    }
}
