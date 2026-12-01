<?php

namespace App\Notifications\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * Links do rodapé dos e-mails de notificação: mudar as preferências (com login) e parar de receber (um clique, sem login).
 */
trait LinksPreferences
{
    /**
     * @return array{preferencesUrl: string, unsubscribeUrl: string}
     */
    protected function preferenceLinks(User $user): array
    {
        return [
            'preferencesUrl' => route('notifications.preferences'),
            'unsubscribeUrl' => URL::signedRoute('notifications.unsubscribe', ['user' => $user->getKey()]),
        ];
    }
}
