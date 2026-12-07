<?php

namespace App\Http\Controllers;

use App\Http\Requests\MoveTasksRequest;
use App\Services\TaskBoardMover;
use App\TaskBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Mover tasks de um quadro para outro comparando as colunas (TaskBoardMover): prévia do mapeamento de cada campo de
 * opção e o movimento em massa com o mapeamento escolhido. A permissão (mover na origem e criar no destino) é conferida
 * task a task; as que não podem ser movidas aparecem na prévia e no resumo com o motivo.
 */
class TaskBoardMoveController extends Controller
{
    public function __construct(private TaskBoardMover $mover) {}

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.TaskBoardMover::MAX_TASKS],
            'ids.*' => ['integer', 'distinct'],
            'to' => ['required', Rule::enum(TaskBoard::class)],
        ], [
            'ids.required' => 'Escolha as tasks.',
            'ids.max' => 'Mova no máximo '.TaskBoardMover::MAX_TASKS.' tasks por vez.',
            'to.required' => 'Escolha o quadro de destino.',
            'to.enum' => 'Quadro inválido.',
        ]);

        return response()->json($this->mover->preview(array_map('intval', $data['ids']), TaskBoard::from($data['to']), $request->user()));
    }

    public function bulk(MoveTasksRequest $request): JsonResponse
    {
        return response()->json($this->mover->move(
            array_map('intval', $request->validated('ids')),
            TaskBoard::from($request->validated('to')),
            $request->mapping(),
            $request->boolean('keep_unmapped'),
            $request->user(),
        ));
    }
}
