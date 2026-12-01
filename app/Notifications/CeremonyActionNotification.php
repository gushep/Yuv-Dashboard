<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\LinksPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso de uma ação ou impedimento da Daily, ou de uma ação da Retrospectiva: cadastrada para a pessoa, concluída,
 * reaberta, descartada ou perto do prazo. Os canais (sininho e/ou e-mail) vêm das preferências de quem recebe.
 *
 * @phpstan-type CeremonyEvent array{source: string, event: string, action_id: int, description: string, actor: string, due_date: ?string, context: string, item_name: string, url: string, occurred_at: string}
 */
class CeremonyActionNotification extends Notification
{
    use LinksPreferences, Queueable;

    /**
     * @param  CeremonyEvent  $payload
     * @param  list<string>  $channels
     */
    public function __construct(public readonly array $payload, public readonly array $channels) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return $this->channels;
    }

    /**
     * @param  CeremonyEvent  $payload
     */
    public static function title(array $payload): string
    {
        $ceremony = $payload['source'] === 'retro' ? 'da Retrospectiva' : 'da Daily';

        return match ($payload['event']) {
            'assigned' => "Nova ação {$ceremony} para você",
            'completed' => "Ação {$ceremony} concluída",
            'reopened' => "Ação {$ceremony} reaberta",
            'dropped' => "Ação {$ceremony} descartada",
            'due_tomorrow' => 'Ação da Retrospectiva vence amanhã',
            'due_today' => 'Ação da Retrospectiva vence hoje',
            default => "Ação {$ceremony} atualizada",
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return ['source' => $this->payload['source'], 'kind' => 'action', 'title' => self::title($this->payload), ...$this->payload];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(mb_strimwidth('[Metrics] '.self::title($this->payload).': '.$this->payload['description'], 0, 160, '…'))
            ->view('mail.ceremony-action', [
                'user' => $notifiable,
                'payload' => $this->payload,
                'title' => self::title($this->payload),
                'footer' => 'Você recebe este e-mail porque ligou os avisos das ações da Daily e da Retrospectiva.',
                ...$this->preferenceLinks($notifiable),
            ]);
    }
}
