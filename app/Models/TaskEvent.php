<?php

namespace App\Models;

use Database\Factories\TaskEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Linha do histórico de uma task: quem mudou, quando, o campo e os valores anterior e novo. `source` diz de onde veio
 * (metrics, monday durante a transição, import da migração).
 *
 * @property Carbon $occurred_at
 */
#[Fillable(['task_id', 'user_id', 'field', 'from_value', 'to_value', 'source', 'occurred_at'])]
class TaskEvent extends Model
{
    /** @use HasFactory<TaskEventFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['from_value' => 'json', 'to_value' => 'json', 'occurred_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
