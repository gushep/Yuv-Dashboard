<?php

namespace App\Models;

use Database\Factories\TaskViewDraftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ajustes não salvos que uma pessoa fez numa visão (modo e a mesma configuração da visão). Só ela vê; a visão de todos
 * continua igual até alguém salvar.
 *
 * @property string $mode
 * @property array<string, mixed> $config
 */
#[Fillable(['user_id', 'task_saved_view_id', 'mode', 'config'])]
class TaskViewDraft extends Model
{
    /** @use HasFactory<TaskViewDraftFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['config' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<TaskSavedView, $this>
     */
    public function view(): BelongsTo
    {
        return $this->belongsTo(TaskSavedView::class, 'task_saved_view_id');
    }
}
