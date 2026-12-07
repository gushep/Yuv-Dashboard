<?php

namespace App\Models;

use Database\Factories\TaskMirrorChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pendência do espelho Metrics → Monday: criar o card, levar os campos alterados, arquivar ou publicar um comentário.
 * Sai da tabela quando o Monday confirma; a que falhou fica com o erro para conferência e para o metrics:mirror-retry.
 *
 * @property string $action
 * @property list<string>|null $fields
 * @property Carbon|null $failed_at
 */
#[Fillable(['task_id', 'task_comment_id', 'action', 'fields', 'attempts', 'last_error', 'failed_at'])]
class TaskMirrorChange extends Model
{
    /** @use HasFactory<TaskMirrorChangeFactory> */
    use HasFactory;

    public const CREATE = 'create';

    public const FIELDS = 'fields';

    public const ARCHIVE = 'archive';

    public const COMMENT = 'comment';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['fields' => 'array', 'attempts' => 'integer', 'failed_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withTrashed();
    }

    /**
     * @return BelongsTo<TaskComment, $this>
     */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(TaskComment::class, 'task_comment_id');
    }
}
