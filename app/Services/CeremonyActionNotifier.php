<?php

namespace App\Services;

use App\Models\DailyAction;
use App\Models\RetrospectiveAction;
use App\Models\User;
use App\Notifications\CeremonyActionNotification;
use App\Screen;
use App\Support\NotificationPreferences;
use Illuminate\Support\Carbon;

/**
 * Avisos das ações e impedimentos da Daily e das ações da Retrospectiva: cadastro com um responsável, conclusão,
 * reabertura, descarte e prazo das ações da Retro. Vão para o responsável e, na Daily, também para quem abriu, menos
 * para quem fez a mudança. Cada pessoa recebe no canal que escolheu; quem escolheu o resumo diário vê no resumo.
 *
 * @phpstan-import-type CeremonyEvent from CeremonyActionNotification
 */
class CeremonyActionNotifier
{
    public function daily(DailyAction $action, string $event, ?User $actor): int
    {
        $action->loadMissing(['daily', 'responsible', 'opener']);
        $recipients = $event === 'assigned' ? [$action->responsible] : [$action->responsible, $action->opener];
        $date = $action->daily?->date?->format('d/m');

        return $this->send($recipients, $actor, Screen::DailyScrum, [
            'source' => 'daily',
            'event' => $event,
            'action_id' => (int) $action->getKey(),
            'description' => (string) $action->description,
            'actor' => (string) $actor?->name,
            'due_date' => null,
            'context' => $date ? "Daily de {$date} · Sprint {$action->sprint}" : "Daily · Sprint {$action->sprint}",
            'item_name' => (string) $action->item_name,
            'url' => url('/'.Screen::DailyScrum->slug()),
            'occurred_at' => now()->toIso8601String(),
        ]);
    }

    public function retro(RetrospectiveAction $action, string $event, ?User $actor): int
    {
        $action->loadMissing(['retrospective', 'responsible']);
        $retro = $action->retrospective;

        return $this->send([$action->responsible], $actor, Screen::SprintRetrospective, [
            'source' => 'retro',
            'event' => $event,
            'action_id' => (int) $action->getKey(),
            'description' => (string) $action->description,
            'actor' => (string) $actor?->name,
            'due_date' => $action->due_date?->toDateString(),
            'context' => $retro ? 'Retro da '.($retro->sprint_name ?: "Sprint {$retro->sprint}") : 'Retrospectiva',
            'item_name' => (string) $action->item_name,
            'url' => url('/'.Screen::SprintRetrospective->slug()),
            'occurred_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Lembrete das ações abertas da Retro: um dia antes do prazo e no dia em que vencem.
     *
     * @return int avisos enviados
     */
    public function dueReminders(?Carbon $today = null): int
    {
        $today ??= now(NotificationPreferences::TIMEZONE)->startOfDay();
        $sent = 0;
        $actions = RetrospectiveAction::query()->where('status', RetrospectiveAction::OPEN)->whereNotNull('responsible_id')
            ->where(fn ($query) => $query->whereDate('due_date', $today->toDateString())->orWhereDate('due_date', $today->copy()->addDay()->toDateString()))->get();
        foreach ($actions as $action) {
            $sent += $this->retro($action, $action->due_date->toDateString() === $today->toDateString() ? 'due_today' : 'due_tomorrow', null);
        }

        return $sent;
    }

    /**
     * @param  list<User|null>  $recipients
     * @param  CeremonyEvent  $payload
     */
    private function send(array $recipients, ?User $actor, Screen $screen, array $payload): int
    {
        $sent = 0;
        $seen = [];
        foreach ($recipients as $user) {
            if ($user === null || isset($seen[$user->getKey()]) || ($actor !== null && $user->is($actor))) {
                continue;
            }
            $seen[$user->getKey()] = true;
            $preferences = $user->notificationPreferences();
            if (! $preferences->wantsEvent('ceremonies') || ! $user->canAccessScreen($screen)) {
                continue;
            }
            $channels = array_values(array_filter([
                $preferences->wantsPlatform() ? 'database' : null,
                $preferences->wantsImmediateEmail() ? 'mail' : null,
            ]));
            if ($channels !== []) {
                $user->notify(new CeremonyActionNotification($payload, $channels));
                $sent++;
            }
        }

        return $sent;
    }
}
