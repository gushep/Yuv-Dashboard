<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\LinksPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail "a cada alteração": as mudanças de uma task numa mesma atualização do Monday viram um único e-mail.
 *
 * @phpstan-import-type TaskChange from TaskActivityNotification
 */
class TaskChangesMail extends Notification
{
    use LinksPreferences, Queueable;

    /**
     * @param  array{id: string, name: string, url: string, details: string}  $item
     * @param  list<TaskChange>  $changes
     */
    public function __construct(public readonly array $item, public readonly array $changes, public readonly bool $involved) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $subject = count($this->changes) === 1
            ? '[Metrics] '.TaskActivityNotification::title($this->changes[0]).': '.$this->item['name']
            : '[Metrics] '.count($this->changes).' alterações em: '.$this->item['name'];

        return (new MailMessage)
            ->subject(mb_strimwidth($subject, 0, 160, '…'))
            ->view('mail.task-changes', [
                'user' => $notifiable,
                'item' => $this->item,
                'changes' => array_map(fn (array $change): array => [...$change, 'title' => TaskActivityNotification::title($change)], $this->changes),
                'intro' => $this->involved ? 'Uma task em que você está envolvido foi alterada.' : 'Uma task do quadro Tarefas foi alterada.',
                'footer' => $this->involved
                    ? 'Você recebe este e-mail porque escolheu “A cada alteração”.'
                    : 'Você recebe este e-mail porque escolheu “Todas as tasks do quadro Tarefas” e “A cada alteração”.',
                ...$this->preferenceLinks($notifiable),
            ]);
    }
}
