<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\LinksPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail de comentário novo numa task, para quem ligou o alerta de comentários por e-mail.
 *
 * @phpstan-import-type TaskChange from TaskActivityNotification
 */
class TaskCommentMail extends Notification
{
    use LinksPreferences, Queueable;

    /**
     * @param  TaskChange  $comment
     */
    public function __construct(public readonly array $comment, public readonly bool $involved) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $author = $this->comment['actor'] !== '' ? $this->comment['actor'] : 'Alguém';

        return (new MailMessage)
            ->subject(mb_strimwidth("[Metrics] {$author} comentou em: {$this->comment['item_name']}", 0, 160, '…'))
            ->view('mail.task-comment', [
                'user' => $notifiable,
                'comment' => $this->comment,
                'author' => $author,
                'intro' => $this->involved ? 'Há um comentário novo em uma task em que você está envolvido.' : 'Há um comentário novo em uma task do quadro Tarefas.',
                'footer' => 'Você recebe este e-mail porque ligou o alerta de comentários. Responder a este e-mail não publica no card.',
                ...$this->preferenceLinks($notifiable),
            ]);
    }
}
