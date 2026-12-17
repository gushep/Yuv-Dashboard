<?php

namespace App\Http\Controllers;

use App\Http\Requests\TaskBulkUpdateRequest;
use App\Services\TaskBulkUpdater;
use Illuminate\Http\JsonResponse;

/**
 * "Alterar campo" da seleção em massa da tela Tarefas (TaskBulkUpdater): grava o mesmo valor em cada task que a pessoa
 * pode editar e devolve o resumo com as atualizadas e as puladas (com o motivo). Status que tira card de sprint
 * responde 409 (`leaves_sprint`) até vir `confirm_leave_sprint` = true.
 */
class TaskBulkUpdateController extends Controller
{
    public function __invoke(TaskBulkUpdateRequest $request, TaskBulkUpdater $updater): JsonResponse
    {
        return response()->json($updater->update(
            array_map('intval', $request->validated('ids')),
            $request->validated('field'),
            $request->validated('value'),
            $request->validated('mode', TaskBulkUpdater::MODES[0]),
            $request->user(),
            $request->boolean('confirm_leave_sprint'),
        ));
    }
}
