<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma execução de automação numa task: deu certo ("ok") ou falhou ("erro", com a mensagem).
 *
 * @property Carbon $ran_at
 */
#[Fillable(['automation_id', 'task_id', 'status', 'message', 'ran_at'])]
class TaskAutomationRun extends Model
{
    public const OK = 'ok';

    public const ERROR = 'erro';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['ran_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<BoardAutomation, $this>
     */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(BoardAutomation::class, 'automation_id');
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withTrashed();
    }
}
