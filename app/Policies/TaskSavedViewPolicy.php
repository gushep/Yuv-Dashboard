<?php

namespace App\Policies;

use App\Models\TaskSavedView;
use App\Models\User;

/**
 * Visões padrão (da equipe): todos com a tela Tarefas veem e usam; só quem tem "Gerenciar visões padrão" altera,
 * reordena e exclui. Visões pessoais: só quem criou vê, altera e exclui.
 */
class TaskSavedViewPolicy
{
    /** Ver, usar, guardar ajustes não salvos e duplicar como pessoal. */
    public function view(User $user, TaskSavedView $taskSavedView): bool
    {
        return $taskSavedView->shared || $taskSavedView->user_id === $user->id;
    }

    public function update(User $user, TaskSavedView $taskSavedView): bool
    {
        if ($taskSavedView->shared) {
            return $user->canManageDefaultViews();
        }

        return $taskSavedView->user_id === $user->id;
    }

    public function delete(User $user, TaskSavedView $taskSavedView): bool
    {
        return $this->update($user, $taskSavedView);
    }
}
