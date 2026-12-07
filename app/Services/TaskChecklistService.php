<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Checklist da task, usado pela API e pelo MCP. Cada ação grava uma linha "checklist" no histórico da task com valores
 * curtos (o texto do item e, ao marcar, o estado), assinada por quem fez.
 */
class TaskChecklistService
{
    public function add(Task $task, string $body, ?User $actor = null): TaskChecklistItem
    {
        $item = $task->checklistItems()->create([
            'body' => $body,
            'position' => (int) $task->checklistItems()->max('position') + 1,
        ]);
        $task->recordEvent('checklist', null, $item->historyLabel(), $actor);

        return $item;
    }

    public function rename(Task $task, TaskChecklistItem $item, string $body, ?User $actor = null): TaskChecklistItem
    {
        $before = $item->historyLabel();
        $item->update(['body' => $body]);
        if ($item->wasChanged('body')) {
            $task->recordEvent('checklist', $before, $item->historyLabel(), $actor);
        }

        return $item;
    }

    /** Marca ou desmarca: marcar guarda quem e quando; desmarcar limpa. */
    public function toggle(Task $task, TaskChecklistItem $item, bool $done, User $actor): TaskChecklistItem
    {
        if ($item->done !== $done) {
            $item->update(['done' => $done, 'done_by' => $done ? $actor->id : null, 'done_at' => $done ? now() : null]);
            $task->recordEvent('checklist', $item->historyLabel(! $done), $item->historyLabel($done), $actor);
        }

        return $item;
    }

    /**
     * Nova ordem: a lista precisa trazer exatamente os itens da task.
     *
     * @param  list<int>  $ids
     *
     * @throws ValidationException
     */
    public function reorder(Task $task, array $ids, ?User $actor = null): void
    {
        $current = $task->checklistItems()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $sorted = $ids;
        sort($sorted);
        $expected = $current;
        sort($expected);
        if ($sorted !== $expected) {
            throw ValidationException::withMessages(['ids' => 'A nova ordem precisa trazer todos os itens do checklist, uma vez cada.']);
        }

        if ($ids !== $current) {
            DB::transaction(function () use ($task, $ids): void {
                foreach ($ids as $index => $id) {
                    $task->checklistItems()->whereKey($id)->update(['position' => $index + 1]);
                }
            });
            $task->recordEvent('checklist', null, 'Itens reordenados', $actor);
        }
    }

    public function remove(Task $task, TaskChecklistItem $item, ?User $actor = null): void
    {
        $label = $item->historyLabel();
        $item->delete();
        $task->recordEvent('checklist', $label, null, $actor);
    }

    /**
     * Itens da task, na ordem.
     *
     * @return list<array{id: int, body: string, done: bool, position: int, doneBy: array{id: int, name: string}|null, doneAt: string|null}>
     */
    public function items(Task $task): array
    {
        return $task->checklistItems()->with('doneBy:id,name')->get()->map->toPayload()->values()->all();
    }
}
