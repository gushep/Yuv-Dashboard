<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Services\TaskChecklistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Checklist da task. Toda ação devolve a lista inteira, na ordem, e grava uma linha "checklist" no histórico da task
 * com valores curtos (o texto do item e, ao marcar, o estado). As regras ficam no TaskChecklistService (também do MCP).
 */
class TaskChecklistController extends Controller
{
    public function __construct(private TaskChecklistService $checklist) {}

    public function index(Task $task): JsonResponse
    {
        return $this->list($task);
    }

    public function store(Request $request, Task $task): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:'.TaskChecklistItem::MAX_BODY]]);
        $this->checklist->add($task, $data['body'], $request->user());

        return $this->list($task, 201);
    }

    public function update(Request $request, Task $task, TaskChecklistItem $checklistItem): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:'.TaskChecklistItem::MAX_BODY]]);
        $this->checklist->rename($task, $checklistItem, $data['body'], $request->user());

        return $this->list($task);
    }

    /** Marca ou desmarca: marcar guarda quem e quando; desmarcar limpa. */
    public function toggle(Request $request, Task $task, TaskChecklistItem $checklistItem): JsonResponse
    {
        $done = (bool) $request->validate(['done' => ['required', 'boolean']])['done'];
        $this->checklist->toggle($task, $checklistItem, $done, $request->user());

        return $this->list($task);
    }

    /** Nova ordem: a lista precisa trazer exatamente os itens da task. */
    public function reorder(Request $request, Task $task): JsonResponse
    {
        $ids = array_map('intval', $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'distinct'],
        ])['ids']);
        $this->checklist->reorder($task, $ids, $request->user());

        return $this->list($task);
    }

    public function destroy(Request $request, Task $task, TaskChecklistItem $checklistItem): JsonResponse
    {
        $this->checklist->remove($task, $checklistItem, $request->user());

        return $this->list($task);
    }

    private function list(Task $task, int $status = 200): JsonResponse
    {
        return response()->json(['items' => $this->checklist->items($task)], $status);
    }
}
