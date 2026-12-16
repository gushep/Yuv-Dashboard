<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;
use App\TaskAction;
use App\TaskBoard;

/**
 * Quem pode fazer o quê nas tasks do Metrics, pelo conjunto único de permissões de task da pessoa
 * (User::taskPermissionList(), padrão: "Atualizar cards" faz tudo, os demais veem e comentam). O Metrics é um quadro
 * único: o quadro da task não muda a resposta. Toda ação exige a tela Tarefas.
 */
class TaskPolicy
{
    /**
     * Confere uma ação nas tasks. Base do gate `task-action`; ação desconhecida é recusada. A forma antiga
     * allows($usuario, $quadro, $acao) continua aceita e ignora o quadro.
     */
    public static function allows(User $user, TaskAction|TaskBoard|string $actionOrBoard, TaskAction|string|null $action = null): bool
    {
        $action ??= $actionOrBoard instanceof TaskBoard ? null : $actionOrBoard;
        $action = is_string($action) ? TaskAction::tryFrom($action) : $action;

        return $action !== null && $user->canPerformTaskAction($action);
    }

    /**
     * Listar as tasks. O quadro, se vier, é ignorado.
     */
    public function viewAny(User $user, TaskBoard|string|null $board = null): bool
    {
        return self::allows($user, TaskAction::View);
    }

    public function view(User $user, Task $task): bool
    {
        return self::allows($user, TaskAction::View);
    }

    /**
     * Criar uma task. O quadro, se vier, é ignorado.
     */
    public function create(User $user, TaskBoard|string|null $board = null): bool
    {
        return self::allows($user, TaskAction::Create);
    }

    /**
     * Editar os campos da task (nome, status, responsáveis, datas...).
     */
    public function update(User $user, Task $task): bool
    {
        return self::allows($user, TaskAction::Edit);
    }

    /**
     * Reordenar a task (arrastar na lista e entre as colunas do Kanban).
     */
    public function move(User $user, Task $task): bool
    {
        return self::allows($user, TaskAction::Move);
    }

    /**
     * Levar a demanda adiante pelo fluxo (aprovar no Funil, planejar do Backlog na sprint): cria uma task nova e marca
     * a decisão na demanda. Exige criar tasks e editar (ou reordenar, a permissão pedida quando o fluxo ainda movia a
     * task). O destino, se vier, é ignorado.
     */
    public function derive(User $user, Task $task, TaskBoard|string|null $target = null): bool
    {
        $origin = self::allows($user, TaskAction::Edit) || self::allows($user, TaskAction::Move);

        return $origin && self::allows($user, TaskAction::Create);
    }

    /**
     * Arquivar ou desarquivar a task.
     */
    public function archive(User $user, Task $task): bool
    {
        return self::allows($user, TaskAction::Archive);
    }

    public function delete(User $user, Task $task): bool
    {
        return self::allows($user, TaskAction::Delete);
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
        return self::allows($user, TaskAction::Comment);
    }
}
