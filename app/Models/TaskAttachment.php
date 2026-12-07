<?php

namespace App\Models;

use Database\Factories\TaskAttachmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Anexo de uma task ou de um comentário, guardado no bucket (`path`). Anexos antigos ainda têm os bytes em `data`, fora da serialização.
 */
#[Fillable(['task_id', 'task_comment_id', 'user_id', 'name', 'mime', 'size', 'data', 'path', 'monday_asset_id'])]
#[Hidden(['data', 'path'])]
class TaskAttachment extends Model
{
    /** @use HasFactory<TaskAttachmentFactory> */
    use HasFactory;

    /** Limite por arquivo para quem está logado. */
    public const MAX_KILOBYTES = 51200;

    /** Limite por arquivo nos formulários públicos, que são anônimos. */
    public const PUBLIC_MAX_KILOBYTES = 10240;

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<TaskComment, $this>
     */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(TaskComment::class, 'task_comment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }
}
