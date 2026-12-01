<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\TestEmailNotification;
use App\Support\NotificationPreferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Preferências de notificação da pessoa: ligar e desligar, canal (sininho, e-mail ou os dois), tipos de aviso, de quais
 * tasks receber e-mail e a frequência. "Parar de receber", no rodapé dos e-mails, desliga o e-mail sem pedir login.
 */
class NotificationPreferencesController extends Controller
{
    public function edit(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('account.notification-preferences', ['user' => $user, 'preferences' => $user->notificationPreferences()]);
    }

    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'channel' => ['required', Rule::in([NotificationPreferences::CHANNEL_PLATFORM, NotificationPreferences::CHANNEL_EMAIL, NotificationPreferences::CHANNEL_BOTH])],
            'events' => ['required', 'array'],
            'events.*' => ['boolean'],
            'email_scope' => ['required', Rule::in([NotificationPreferences::SCOPE_INVOLVED, NotificationPreferences::SCOPE_ALL])],
            'email_frequency' => ['required', Rule::in([NotificationPreferences::FREQUENCY_EACH, NotificationPreferences::FREQUENCY_DAILY])],
            'digest_hour' => ['required', 'integer', Rule::in(NotificationPreferences::DIGEST_HOURS)],
            'email_comments' => ['required', 'boolean'],
        ], [
            'channel.required' => 'Escolha como quer receber.',
            'email_scope.required' => 'Escolha de quais tasks quer receber e-mail.',
            'email_frequency.required' => 'Escolha a frequência dos e-mails.',
        ]);
        $events = [];
        foreach (NotificationPreferences::EVENTS as $event) {
            $events[$event] = (bool) ($data['events'][$event] ?? false);
        }
        $user->saveNotificationPreferences($user->notificationPreferences()->with([
            'enabled' => (bool) $data['enabled'],
            'channel' => $data['channel'],
            'events' => $events,
            'email_scope' => $data['email_scope'],
            'email_frequency' => $data['email_frequency'],
            'digest_hour' => (int) $data['digest_hour'],
            'email_comments' => (bool) $data['email_comments'],
        ]));

        return redirect()->route('notifications.preferences')->with('status', $data['enabled'] ? 'Preferências salvas. Os avisos começam a partir de agora.' : 'Notificações desligadas.');
    }

    public function test(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        try {
            $user->notify(new TestEmailNotification);
        } catch (Throwable $exception) {
            Log::warning('Falha ao enviar o e-mail de teste das notificações.', ['user_id' => $user->getKey(), 'error' => $exception->getMessage()]);

            return redirect()->route('notifications.preferences')->with('warning', 'Não foi possível enviar o e-mail de teste agora. Tente de novo mais tarde.');
        }

        return redirect()->route('notifications.preferences')->with('status', "E-mail de teste enviado para {$user->email}.");
    }

    /**
     * Link "Parar de receber" do e-mail (assinado, sem login): quem recebia no sininho e por e-mail fica só no sininho;
     * quem recebia só por e-mail tem as notificações desligadas.
     */
    public function unsubscribe(User $user): View
    {
        $preferences = $user->notificationPreferences();
        if ($preferences->wantsEmail()) {
            $user->saveNotificationPreferences($preferences->channel === NotificationPreferences::CHANNEL_BOTH
                ? $preferences->with(['channel' => NotificationPreferences::CHANNEL_PLATFORM])
                : $preferences->with(['enabled' => false]));
        }

        return view('account.unsubscribed', ['user' => $user->fresh()]);
    }
}
