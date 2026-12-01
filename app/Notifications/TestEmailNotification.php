<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\LinksPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail de teste das preferências de notificação: confirma que o endereço recebe os avisos do Metrics.
 */
class TestEmailNotification extends Notification
{
    use LinksPreferences, Queueable;

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('[Metrics] E-mail de teste das notificações')
            ->view('mail.test', [
                'user' => $notifiable,
                'footer' => 'Enviado a pedido seu, pela tela de preferências de notificação.',
                ...$this->preferenceLinks($notifiable),
            ]);
    }
}
