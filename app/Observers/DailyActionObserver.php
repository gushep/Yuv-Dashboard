<?php

namespace App\Observers;

use App\Models\DailyAction;
use App\Models\User;
use App\Services\CeremonyActionNotifier;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * Avisa o responsável quando uma ação ou impedimento da Daily é cadastrado para ele, e o responsável e quem abriu
 * quando ela é concluída, reaberta ou muda de responsável. Roda depois da transação, para não avisar o que foi desfeito.
 */
class DailyActionObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private CeremonyActionNotifier $notifier) {}

    public function created(DailyAction $action): void
    {
        if ($action->responsible_id !== null) {
            $this->notifier->daily($action, 'assigned', $this->actor());
        }
    }

    public function updated(DailyAction $action): void
    {
        if ($action->wasChanged('responsible_id') && $action->responsible_id !== null) {
            $this->notifier->daily($action, 'assigned', $this->actor());
        }
        if ($action->wasChanged('status')) {
            $this->notifier->daily($action, $action->isDone() ? 'completed' : 'reopened', $this->actor());
        }
    }

    private function actor(): ?User
    {
        $user = auth()->user() ?? request()->user();

        return $user instanceof User ? $user : null;
    }
}
