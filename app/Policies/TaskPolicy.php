<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;
use App\TaskAction;
use App\TaskBoard;

/**
 * Quem pode fazer o quê nas tasks do Metrics, pelo quadro da task (Funil, Backlog, Tarefas) e pelas permissões do
 * usuário nesse quadro (User::boardPermissionMap(), padrão: "Atualizar cards" faz tudo, os demais veem e comentam).
 * Toda ação exige a tela Tarefas.
 */
class TaskPolicy
{
    /**
     * Confere uma ação num quadro. Base do gate `task-action`; quadro ou ação desconhecidos são recusados.
     */
    public static function allows(User $user, TaskBoard|string $board, TaskAction|string $action): bool
    {
        $board = is_string($board) ? TaskBoard::tryFrom($board) : $board;
        $action = is_string($action) ? TaskAction::tryFrom($action) : $action;

        return $board !== null && $action !== null && $user->canPerformTaskAction($board, $action);
    }

    /**
     * Listar as tasks de um quadro; sem quadro, basta ver algum deles.
     */
    public function viewAny(User $user, TaskBoard|string|null $board = null): bool
    {
        return $this->allowedOnAnyBoard($user, $board, TaskAction::View);
    }

    public function view(User $user, Task $task): bool
    {
        return self::allows($user, $task->board, TaskAction::View);
    }

    /**
     * Criar uma task no quadro informado; sem quadro, basta poder criar em algum deles (ex.: mostrar o botão).
     */
    public function create(User $user, TaskBoard|string|null $board = null): bool
    {
        return $this->allowedOnAnyBoard($user, $board, TaskAction::Create);
    }

    /**
     * Editar os campos da task (nome, status, responsáveis, datas...).
     */
    public function update(User $user, Task $task): bool
    {
        return self::allows($user, $task->board, TaskAction::Edit);
    }

    /**
     * Mover a task (ordem e coluna no quadro). Levar para outro quadro também exige poder criar no quadro de destino.
     */
    public function move(User $user, Task $task, TaskBoard|string|null $target = null): bool
    {
        if (! self::allows($user, $task->board, TaskAction::Move)) {
            return false;
        }
        if ($target === null) {
            return true;
        }
        $targetBoard = is_string($target) ? TaskBoard::tryFrom($target) : $target;

        return $targetBoard === $task->board || ($targetBoard !== null && self::allows($user, $targetBoard, TaskAction::Create));
    }

    /**
     * Arquivar ou desarquivar a task.
     */
    public function archive(User $user, Task $task): bool
    {
        return self::allows($user, $task->board, TaskAction::Archive);
    }

    public function delete(User $user, Task $task): bool
    {
        return self::allows($user, $task->board, TaskAction::Delete);
    }

    /**
     * Desfazer a exclusão (a task usa SoftDeletes): quem pode excluir pode restaurar.
     */
    public function restore(User $user, Task $task): bool
    {
        return $this->delete($user, $task);
    }

    public function forceDelete(User $user, Task $task): bool
    {
        return $this->delete($user, $task);
    }

    /**
     * Comentar e anexar arquivos nos comentários da task.
     */
    public function comment(User $user, Task $task): bool
    {
        return self::allows($user, $task->board, TaskAction::Comment);
    }

    private function allowedOnAnyBoard(User $user, TaskBoard|string|null $board, TaskAction $action): bool
    {
        if ($board !== null) {
            return self::allows($user, $board, $action);
        }

        return collect(TaskBoard::cases())->contains(fn (TaskBoard $each): bool => self::allows($user, $each, $action));
    }
}
