<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Aviso no sininho de uma mudança numa task: status, outro campo, task atribuída, comentário novo e, nas tasks próprias
 * do Metrics (com task_id), também mudança de quadro, arquivamento, exclusão e várias alterações do mesmo salvamento.
 *
 * @phpstan-type TaskChange array{kind: string, item_id: string, task_id?: int, item_name: string, item_url: string, field: string, from: string, to: string, text: string, actor: string, occurred_at: string}
 */
class TaskActivityNotification extends Notification
{
    use Queueable;

    /**
     * @param  TaskChange  $change
     */
    public function __construct(public readonly array $change) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /**
     * Título curto do aviso, como aparece no sininho e no assunto do e-mail.
     *
     * @param  TaskChange  $change
     */
    public static function title(array $change): string
    {
        return match ($change['kind']) {
            'status' => 'Status alterado',
            'assigned' => 'Task atribuída a você',
            'comment' => 'Novo comentário',
            'moved' => 'Task movida de quadro',
            'archived' => 'Task arquivada',
            'unarchived' => 'Task desarquivada',
            'deleted' => 'Task excluída',
            'restored' => 'Task restaurada',
            'changes' => 'Task alterada',
            'automation' => 'Automação do quadro',
            default => ($change['field'] !== '' ? $change['field'] : 'Campo').' alterado',
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return [
            'source' => 'task',
            'title' => self::title($this->change),
            'url' => $this->change['item_url'],
            ...$this->change,
        ];
    }
}
