<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use App\Notifications\TaskActivityNotification;
use App\Notifications\TaskCommentMail;
use App\Screen;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Comentários das tasks próprias do Metrics: criar (com menções e anexos no mesmo envio), editar (só quem escreveu) e
 * excluir (quem escreveu ou quem tem "Atualizar cards"; fica na lixeira). Cada comentário novo entra no histórico e
 * avisa os envolvidos na task e as pessoas marcadas, nas mesmas regras de preferência dos avisos do quadro Tarefas
 * (sininho e e-mail de comentário), sem passar pelo Monday.
 *
 * @phpstan-import-type TaskChange from TaskActivityNotification
 * @phpstan-import-type AttachmentPayload from TaskAttachmentService
 *
 * @phpstan-type CommentPayload array{id: int, taskId: int, author: array{id: int|null, name: string, avatarUrl: string|null}, body: string, mentions: list<array{id: int, name: string}>, attachments: list<AttachmentPayload>, createdAt: string|null, editedAt: string|null, canEdit: bool, canDelete: bool}
 */
class TaskCommentService
{
    public function __construct(private TaskAttachmentService $attachments, private OwnTaskInvolvement $involvement) {}

    /**
     * @param  list<UploadedFile>  $files
     */
    public function create(Task $task, User $author, string $body, array $files = []): TaskComment
    {
        $comment = DB::transaction(function () use ($task, $author, $body, $files): TaskComment {
            $comment = $task->comments()->create(['user_id' => $author->getKey(), 'body' => self::body($body)]);
            $comment->syncMentions();
            foreach ($files as $file) {
                $this->attachments->store($task, $file, $author, $comment);
            }
            $task->recordEvent('comment', null, $comment->getKey(), $author);

            return $comment;
        });
        $mentioned = $comment->mentions()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        $this->notify($task, $comment, $author, [...$this->involvement->userIds($task), ...$mentioned]);

        return $comment;
    }

    /**
     * Troca o texto e marca como editado. Só quem passou a ser marcado na edição é avisado.
     *
     * @throws AuthorizationException
     */
    public function update(TaskComment $comment, User $author, string $body): TaskComment
    {
        if (! $this->canEdit($comment, $author)) {
            throw new AuthorizationException('Só quem escreveu pode editar o comentário.');
        }
        $before = $comment->mentions()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        DB::transaction(function () use ($comment, $body): void {
            $comment->update(['body' => self::body($body), 'edited_at' => now()]);
            $comment->syncMentions();
        });
        $added = array_values(array_diff($comment->mentions()->pluck('users.id')->map(fn ($id): int => (int) $id)->all(), $before));
        if ($added !== [] && $comment->task !== null) {
            $this->notify($comment->task, $comment, $author, $added, onlyListed: true);
        }

        return $comment;
    }

    /**
     * Manda o comentário para a lixeira (soft delete); os anexos dele deixam de aparecer junto.
     *
     * @throws AuthorizationException
     */
    public function delete(TaskComment $comment, User $actor): void
    {
        if (! $this->canDelete($comment, $actor)) {
            throw new AuthorizationException('Você não pode excluir este comentário.');
        }
        DB::transaction(function () use ($comment, $actor): void {
            $comment->delete();
            $comment->task?->recordEvent('comment', $comment->getKey(), null, $actor);
        });
    }

    /**
     * Texto do comentário como foi digitado ou colado: espaços, indentação e quebras de linha ficam. O trim só decide se
     * ele está vazio (só espaços vira texto vazio, para o comentário que tem apenas anexos).
     */
    public static function body(string $body): string
    {
        return trim($body) === '' ? '' : $body;
    }

    public function canEdit(TaskComment $comment, User $user): bool
    {
        return $comment->task !== null && $user->can('comment', $comment->task)
            && $comment->user_id !== null && (int) $comment->user_id === (int) $user->getKey();
    }

    public function canDelete(TaskComment $comment, User $user): bool
    {
        return $comment->task !== null && $user->can('comment', $comment->task)
            && ($this->canEdit($comment, $user) || $user->can('update', $comment->task));
    }

    /**
     * Dados do comentário para as telas: autor com foto, texto, menções e anexos (sem os bytes).
     *
     * @return CommentPayload
     */
    public function payload(TaskComment $comment, User $viewer): array
    {
        $comment->loadMissing(['user', 'mentions', 'attachments.user', 'task']);

        return [
            'id' => (int) $comment->getKey(),
            'taskId' => (int) $comment->task_id,
            'author' => [
                'id' => $comment->user_id === null ? null : (int) $comment->user_id,
                'name' => $comment->authorName(),
                'avatarUrl' => $comment->user?->avatarUrl(),
            ],
            'body' => (string) $comment->body,
            'mentions' => $comment->mentions->map(fn (User $user): array => ['id' => (int) $user->getKey(), 'name' => (string) $user->name])->values()->all(),
            'attachments' => $comment->attachments->map(fn ($attachment): array => $this->attachments->payload($attachment))->values()->all(),
            'createdAt' => $comment->created_at?->toIso8601String(),
            'editedAt' => $comment->edited_at?->toIso8601String(),
            'canEdit' => $this->canEdit($comment, $viewer),
            'canDelete' => $this->canDelete($comment, $viewer),
        ];
    }

    /**
     * Avisa os destinatários do comentário (menos quem escreveu). No sininho só os envolvidos com acesso à tela
     * Tarefas; por e-mail os envolvidos e quem pediu e-mail de todas as tasks, se ligou o alerta de comentários. Com
     * onlyListed (menção nova numa edição), só as pessoas informadas.
     *
     * @param  list<int>  $involvedIds
     * @return array{platform: int, emails: int}
     */
    private function notify(Task $task, TaskComment $comment, User $author, array $involvedIds, bool $onlyListed = false): array
    {
        $involvedIds = array_values(array_diff(array_unique($involvedIds), [(int) $author->getKey()]));
        $change = $this->change($task, $comment, $author);
        $now = now();
        $platform = 0;
        $emails = 0;
        $users = User::query()->whereKeyNot($author->getKey())->get()->filter(fn (User $user): bool => $user->notificationPreferences()->enabled);
        foreach ($users as $user) {
            $preferences = $user->notificationPreferences();
            $involved = in_array((int) $user->getKey(), $involvedIds, true);
            if (! $preferences->covers($now) || ! $preferences->wantsEvent('comments')) {
                continue;
            }
            if ($involved && $preferences->wantsPlatform() && $user->canAccessScreen(Screen::RawData)) {
                $user->notify(new TaskActivityNotification($change));
                $platform++;
            }
            if ($preferences->wantsEmail() && $preferences->emailComments && ($involved || (! $onlyListed && $preferences->emailsAllTasks()))) {
                $user->notify(new TaskCommentMail($change, $involved));
                $emails++;
            }
        }

        return ['platform' => $platform, 'emails' => $emails];
    }

    /**
     * Aviso no formato das mudanças do quadro, com o link que abre o modal da task no Metrics. As menções vão como @Nome.
     *
     * @return TaskChange
     */
    private function change(Task $task, TaskComment $comment, User $author): array
    {
        $itemId = (string) $task->getKey();
        $text = (string) preg_replace(TaskComment::MENTION_PATTERN, '@$1', (string) $comment->body);

        return [
            'kind' => 'comment',
            'item_id' => $itemId,
            'task_id' => (int) $task->getKey(),
            'item_name' => filled($task->name) ? (string) $task->name : 'Task '.$itemId,
            'item_url' => OwnTaskChangeReader::taskLink((int) $task->getKey()),
            'field' => '',
            'from' => '',
            'to' => '',
            'text' => mb_strimwidth($text, 0, 600, '…'),
            'actor' => (string) $author->name,
            'occurred_at' => ($comment->edited_at ?? $comment->created_at ?? now())->toIso8601String(),
        ];
    }
}
