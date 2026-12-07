<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskEvent;
use App\Models\User;
use App\Notifications\TaskActivityNotification;
use App\Notifications\TaskChangesMail;
use App\Observers\TaskObserver;
use App\Support\SprintRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Avisos imediatos das tasks próprias do Metrics a partir do histórico (task_events): sininho e e-mail "a cada
 * alteração" para os envolvidos (OwnTaskInvolvement), conforme as preferências de cada pessoa, e o canal do Bombeiro
 * para as tasks de suporte. Quem fez a mudança não é avisado. Só as origens metrics, form e automation avisam
 * (OwnTaskChangeReader); import e monday nunca.
 *
 * Agrupamento: o listener de TaskEvent::created só guarda o id do evento num buffer por task (este serviço é singleton)
 * e agenda uma única descarga com defer(), que roda depois da resposta HTTP (ou no fim do comando ou do job). Assim
 * todos os campos gravados no mesmo salvamento (update + responsáveis + sprints + automações) viram um aviso só por
 * pessoa: no sininho, uma linha "Task alterada" com os campos (a atribuição a você continua em linha própria); no
 * e-mail, um TaskChangesMail com todas as mudanças. Os campos que a automação preencheu junto com a mudança da pessoa
 * não entram (só avisam quando a automação foi a única mudança). Na descarga os eventos são relidos do banco, então o que foi
 * desfeito por rollback não avisa. Se a resposta falhar (erro HTTP ou comando com erro), o Laravel descarta o defer e
 * nada avisa naquela hora. Não há reenvio: aviso perdido não volta (o histórico continua no modal).
 *
 * @phpstan-import-type TaskChange from TaskActivityNotification
 */
class OwnTaskNotifier
{
    /** @var array<int, list<int>> ids dos eventos pendentes, por task */
    private array $pending = [];

    public function __construct(private OwnTaskChangeReader $reader, private OwnTaskInvolvement $involvement, private BombeiroNotifier $bombeiro) {}

    /**
     * Linha nova do histórico: entra no buffer da task e agenda a descarga, se ainda não foi agendada.
     */
    public function record(TaskEvent $event): void
    {
        $bombeiro = $event->field === 'created' && in_array((string) $event->source, ['metrics', 'form'], true);
        if (! $bombeiro && ! $this->reader->notifiable($event)) {
            return;
        }
        $this->pending[(int) $event->task_id][] = (int) $event->getKey();
        // Com nome, o Laravel guarda uma só descarga, por mais eventos que o salvamento grave.
        defer(fn () => $this->flush(), 'own-task-notices');
    }

    /**
     * Manda os avisos de tudo o que está no buffer, uma vez por task.
     *
     * @return array{platform: int, emails: int, bombeiro: int}
     */
    public function flush(): array
    {
        $pending = $this->pending;
        $this->pending = [];
        $sent = ['platform' => 0, 'emails' => 0, 'bombeiro' => 0];
        foreach ($pending as $taskId => $eventIds) {
            try {
                $result = $this->notifyTask($taskId, $eventIds);
            } catch (Throwable $exception) {
                report($exception);
                Log::warning('Falha ao gerar os avisos da task.', ['task' => $taskId, 'error' => $exception->getMessage()]);

                continue;
            }
            foreach ($result as $channel => $count) {
                $sent[$channel] += $count;
            }
        }

        return $sent;
    }

    /**
     * @param  list<int>  $eventIds
     * @return array{platform: int, emails: int, bombeiro: int}
     */
    private function notifyTask(int $taskId, array $eventIds): array
    {
        $task = Task::withTrashed()->find($taskId);
        $events = TaskEvent::query()->whereKey($eventIds)->orderBy('occurred_at')->orderBy('id')->get();
        if ($task === null || $events->isEmpty()) {
            return ['platform' => 0, 'emails' => 0, 'bombeiro' => 0];
        }
        $names = User::query()->whereKey($this->reader->peopleIds($events))->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
        $bombeiro = $this->bombeiro($task, $events, $names);

        $changes = $events->filter(fn (TaskEvent $event): bool => $this->reader->notifiable($event));
        // Campo preenchido pela automação no mesmo salvamento (ex.: Data início ao mudar o status) é consequência da mudança da pessoa: não vira aviso à parte.
        if ($changes->contains(fn (TaskEvent $event): bool => $event->source !== TaskObserver::AUTOMATION_SOURCE)) {
            $changes = $changes->reject(fn (TaskEvent $event): bool => $event->source === TaskObserver::AUTOMATION_SOURCE);
        }
        if ($changes->isEmpty() || OwnTaskChangeReader::coveredByMonday($task)) {
            return ['platform' => 0, 'emails' => 0, 'bombeiro' => $bombeiro];
        }
        $users = User::query()->get()->filter(fn (User $user): bool => $user->notificationPreferences()->enabled);
        if ($users->isEmpty()) {
            return ['platform' => 0, 'emails' => 0, 'bombeiro' => $bombeiro];
        }
        $entries = $changes->map(fn (TaskEvent $event): array => [
            'change' => $this->reader->change($event, $task, $names),
            'actor' => $event->user_id === null ? null : (int) $event->user_id,
            'assigned' => $this->reader->assignedUserIds($event),
            'at' => $event->occurred_at,
        ])->values()->all();

        return [...$this->deliver($task, $users, $entries, $this->involvement->userIds($task)), 'bombeiro' => $bombeiro];
    }

    /**
     * @param  Collection<int, User>  $users
     * @param  list<array{change: TaskChange, actor: ?int, assigned: list<int>, at: Carbon}>  $entries
     * @param  list<int>  $involvedIds
     * @return array{platform: int, emails: int}
     */
    private function deliver(Task $task, Collection $users, array $entries, array $involvedIds): array
    {
        $platform = 0;
        $emails = 0;
        foreach ($users as $user) {
            $userId = (int) $user->getKey();
            if (! $user->can('view', $task)) {
                continue;
            }
            $preferences = $user->notificationPreferences();
            $involved = in_array($userId, $involvedIds, true);
            $assignedNotices = [];
            $notices = [];
            $mail = [];
            $mailInvolved = false;
            foreach ($entries as $entry) {
                if ($entry['actor'] === $userId || ! $preferences->covers($entry['at'])) {
                    continue;
                }
                $assignedToMe = in_array($userId, $entry['assigned'], true);
                if (! $preferences->wantsEvent($assignedToMe ? 'assigned' : OwnTaskChangeReader::preference($entry['change']['kind']))) {
                    continue;
                }
                $notice = $assignedToMe ? [...$entry['change'], 'kind' => 'assigned'] : $entry['change'];
                if ($preferences->wantsPlatform() && ($involved || $assignedToMe)) {
                    if ($assignedToMe) {
                        $assignedNotices[] = $notice;
                    } else {
                        $notices[] = $notice;
                    }
                }
                if ($preferences->wantsImmediateEmail() && ($involved || $assignedToMe || $preferences->emailsAllTasks())) {
                    $mail[] = $notice;
                    $mailInvolved = $mailInvolved || $involved || $assignedToMe;
                }
            }
            $grouped = count($notices) > 1 ? [$this->grouped($notices)] : $notices;
            foreach ([...$assignedNotices, ...$grouped] as $notice) {
                $user->notify(new TaskActivityNotification($notice));
                $platform++;
            }
            if ($mail !== []) {
                $item = ['id' => (string) $task->getKey(), 'name' => $mail[0]['item_name'], 'url' => $mail[0]['item_url'], 'details' => $this->reader->details($task)];
                $user->notify(new TaskChangesMail($item, $mail, $mailInvolved));
                $emails++;
            }
        }

        return ['platform' => $platform, 'emails' => $emails];
    }

    /**
     * Várias mudanças do mesmo salvamento num aviso só: "Task alterada", com cada campo no texto.
     *
     * @param  non-empty-list<TaskChange>  $notices
     * @return TaskChange
     */
    private function grouped(array $notices): array
    {
        $parts = array_map(function (array $notice): string {
            $values = $notice['from'] !== '' || $notice['to'] !== '' ? ': '.($notice['from'] !== '' ? $notice['from'] : '—').' → '.($notice['to'] !== '' ? $notice['to'] : '—') : '';

            return ($notice['field'] !== '' ? $notice['field'] : TaskActivityNotification::title($notice)).$values;
        }, $notices);
        $last = $notices[array_key_last($notices)];

        return [
            ...$notices[0],
            'kind' => 'changes',
            'field' => count($notices).' campos',
            'from' => '',
            'to' => '',
            'text' => mb_strimwidth(implode(' · ', $parts), 0, 600, '…'),
            'occurred_at' => $last['occurred_at'],
        ];
    }

    /**
     * Canal do Bombeiro: task nova de suporte criada no Metrics (formulário público, Novo Ticket ou tela) e mudança de
     * status de suporte que não chega pelo log do Monday.
     *
     * @param  Collection<int, TaskEvent>  $events
     * @param  array<int, string>  $names
     */
    private function bombeiro(Task $task, Collection $events, array $names): int
    {
        if (SprintRules::normalize($task->type) !== 'suporte') {
            return 0;
        }
        $sent = 0;
        foreach ($events as $event) {
            $author = $event->user_id !== null ? ($names[(int) $event->user_id] ?? null) : null;
            if ($event->field === 'created' && in_array((string) $event->source, ['metrics', 'form'], true)) {
                $this->bombeiro->ownTicketCreated($task, $author ?? ($event->source === 'form' && filled($task->requester_name) ? $task->requester_name.' (formulário)' : 'Metrics'));
                $sent++;
            } elseif ($event->field === 'status' && ! OwnTaskChangeReader::coveredByMonday($task)) {
                $this->bombeiro->ownStatusChanged($task, $this->reader->text('status', $event->from_value), $this->reader->text('status', $event->to_value), $author);
                $sent++;
            }
        }

        return $sent;
    }
}
