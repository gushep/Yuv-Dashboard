<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Link para criar uma senha nova (Esqueci minha senha). É e-mail de segurança: sai mesmo para quem desligou as
 * notificações.
 */
class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $token) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.users.expire', 60);

        return (new MailMessage)
            ->subject('[Metrics] Redefinir sua senha')
            ->view('mail.reset-password', [
                'user' => $notifiable,
                'url' => route('password.reset', ['token' => $this->token, 'email' => $notifiable->email]),
                'minutes' => $minutes,
                'footer' => 'E-mail de segurança. Ele é enviado mesmo para quem desligou as notificações.',
            ]);
    }
}
