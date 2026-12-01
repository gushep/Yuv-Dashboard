<?php

namespace App\Observers;

use App\Models\RetrospectiveAction;
use App\Models\User;
use App\Services\CeremonyActionNotifier;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * Avisa o responsável quando uma ação da Retrospectiva é cadastrada para ele, concluída, descartada ou reaberta.
 * Roda depois da transação, para não avisar o que foi desfeito.
 */
class RetrospectiveActionObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private CeremonyActionNotifier $notifier) {}

    public function created(RetrospectiveAction $action): void
    {
        if ($action->responsible_id !== null) {
            $this->notifier->retro($action, 'assigned', $this->actor());
        }
    }

    public function updated(RetrospectiveAction $action): void
    {
        if ($action->wasChanged('responsible_id') && $action->responsible_id !== null) {
            $this->notifier->retro($action, 'assigned', $this->actor());
        }
        if ($action->wasChanged('status')) {
            $event = match ($action->status) {
                RetrospectiveAction::DONE => 'completed',
                RetrospectiveAction::DROPPED => 'dropped',
                default => 'reopened',
            };
            $this->notifier->retro($action, $event, $this->actor());
        }
    }

    private function actor(): ?User
    {
        $user = auth()->user() ?? request()->user();

        return $user instanceof User ? $user : null;
    }
}
