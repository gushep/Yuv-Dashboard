<?php

namespace App\Models;

use Database\Factories\TaskChecklistItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Item do checklist de uma task. Marcar guarda quem marcou e quando; desmarcar limpa os dois.
 *
 * @property bool $done
 * @property int $position
 * @property Carbon|null $done_at
 */
#[Fillable(['task_id', 'body', 'done', 'position', 'done_by', 'done_at'])]
class TaskChecklistItem extends Model
{
    /** @use HasFactory<TaskChecklistItemFactory> */
    use HasFactory;

    /** Tamanho máximo do texto de um item. */
    public const MAX_BODY = 500;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['done' => 'boolean', 'position' => 'integer', 'done_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    /** Texto curto do item para o histórico da task, com o estado quando pedido: "[x] Revisar PR". */
    public function historyLabel(?bool $done = null): string
    {
        $text = Str::limit((string) $this->body, 120);

        return $done === null ? $text : ($done ? '[x] ' : '[ ] ').$text;
    }

    /**
     * @return array{id: int, body: string, done: bool, position: int, doneBy: array{id: int, name: string}|null, doneAt: string|null}
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'body' => (string) $this->body,
            'done' => $this->done,
            'position' => $this->position,
            'doneBy' => $this->doneBy ? ['id' => $this->doneBy->id, 'name' => $this->doneBy->name] : null,
            'doneAt' => $this->done_at?->toIso8601String(),
        ];
    }
}
