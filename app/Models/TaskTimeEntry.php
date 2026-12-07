<?php

namespace App\Models;

use Database\Factories\TaskTimeEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lançamento do rastreamento de tempo de uma task: um cronômetro (sem stopped_at enquanto roda) ou um lançamento
 * manual. Só os lançamentos encerrados somam no tempo real da task.
 *
 * @property Carbon $started_at
 * @property Carbon|null $stopped_at
 * @property int $seconds
 */
#[Fillable(['task_id', 'user_id', 'started_at', 'stopped_at', 'seconds', 'note'])]
class TaskTimeEntry extends Model
{
    /** @use HasFactory<TaskTimeEntryFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'stopped_at' => 'datetime', 'seconds' => 'integer'];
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
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Cronômetros rodando.
     *
     * @param  Builder<TaskTimeEntry>  $query
     * @return Builder<TaskTimeEntry>
     */
    public function scopeRunning(Builder $query): Builder
    {
        return $query->whereNull('stopped_at');
    }

    public function isRunning(): bool
    {
        return $this->stopped_at === null;
    }

    /**
     * Horas decimais que o lançamento soma no tempo real da task (o mesmo valor sai ao excluí-lo).
     */
    public function hours(): float
    {
        return round($this->seconds / 3600, 2);
    }

    /**
     * @return array{id: int, user: array{id: int, name: string}|null, startedAt: string, stoppedAt: string|null, seconds: int, note: string|null, running: bool, mine: bool}
     */
    public function toPayload(?User $viewer = null): array
    {
        return [
            'id' => $this->id,
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'startedAt' => $this->started_at->toIso8601String(),
            'stoppedAt' => $this->stopped_at?->toIso8601String(),
            'seconds' => $this->seconds,
            'note' => $this->note,
            'running' => $this->isRunning(),
            'mine' => $viewer !== null && $this->user_id === $viewer->id,
        ];
    }
}
