<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\LinksPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Resumo diário por e-mail: mudanças de status (anterior → novo), outras alterações, comentários e as ações da Daily e
 * da Retro do período. Só é enviado quando há alguma mudança.
 *
 * @phpstan-type Digest array{period: string, scopeAll: bool, hourLabel: string, status: list<array{item_name: string, item_url: string, from: string, to: string, actor: string, at: string, count: int}>, changes: list<array{item_name: string, item_url: string, field: string, from: string, to: string, actor: string}>, comments: list<array{item_name: string, item_url: string, count: int, authors: string}>, actions: list<array{label: string, description: string, context: string, late: bool}>}
 */
class DailyDigestNotification extends Notification
{
    use LinksPreferences, Queueable;

    /**
     * @param  Digest  $digest
     */
    public function __construct(public readonly array $digest) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $statusCount = count($this->digest['status']);
        $subject = $statusCount > 0
            ? "[Metrics] Resumo de {$this->digest['period']}: {$statusCount} ".($statusCount === 1 ? 'task mudou' : 'tasks mudaram').' de status'
            : "[Metrics] Resumo de {$this->digest['period']}";

        return (new MailMessage)
            ->subject($subject)
            ->view('mail.daily-digest', [
                'user' => $notifiable,
                'digest' => $this->digest,
                'headline' => 'Resumo diário',
                'footer' => ($this->digest['scopeAll'] ? 'Você escolheu “Todas as tasks do quadro Tarefas” e “Resumo diário”. ' : 'Você escolheu “Resumo diário” das tasks em que está envolvido. ')
                    ."Enviado de segunda a sexta às {$this->digest['hourLabel']}, só nos dias com mudança.",
                ...$this->preferenceLinks($notifiable),
            ]);
    }
}
