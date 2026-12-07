<?php

namespace App\Observers;

use App\Models\User;
use App\Services\AssigneeBackfill;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * Quando a conta passa a ter vínculo com o Monday (pelo perfil, pela tela de Usuários ou já criada vinculada), as tasks
 * importadas em que essa pessoa era responsável no Monday ganham a conta como responsável (AssigneeBackfill).
 */
class UserObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private AssigneeBackfill $backfill) {}

    public function created(User $user): void
    {
        if (filled($user->monday_user_id)) {
            $this->backfill->forUser($user);
        }
    }

    public function updated(User $user): void
    {
        if ($user->wasChanged('monday_user_id') && filled($user->monday_user_id)) {
            $this->backfill->forUser($user);
        }
    }
}
