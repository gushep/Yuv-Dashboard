<?php

namespace App\Policies;

use App\Models\TaskSavedView;
use App\Models\User;
use App\TaskAction;

/**
 * Visões pessoais: só quem criou altera ou exclui. Visões compartilhadas (abas do quadro): quem pode editar o quadro.
 */
class TaskSavedViewPolicy
{
    public function update(User $user, TaskSavedView $taskSavedView): bool
    {
        if ($taskSavedView->shared) {
            return TaskPolicy::allows($user, $taskSavedView->board, TaskAction::Edit);
        }

        return $taskSavedView->user_id === $user->id;
    }

    public function delete(User $user, TaskSavedView $taskSavedView): bool
    {
        return $this->update($user, $taskSavedView);
    }
}
