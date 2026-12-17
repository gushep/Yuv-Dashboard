<?php

namespace App\Models;

use App\Support\SprintRules;
use Database\Factories\EpicFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Épico que agrupa tasks, com período para a linha do tempo do roadmap.
 *
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property Carbon|null $archived_at
 */
#[Fillable(['name', 'description', 'status', 'starts_on', 'ends_on', 'archived_at', 'monday_item_id'])]
class Epic extends Model
{
    /** @use HasFactory<EpicFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'archived_at' => 'datetime'];
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Progresso pelas tasks do épico: concluído é só "Concluído" (antes "Implementado", SprintRules); as retiradas do escopo (canceladas,
     * descontinuadas, despriorizadas) e as arquivadas ficam fora do total. Usa as tasks já carregadas quando houver.
     *
     * @return array{done: int, total: int, percent: int, estimateHours: float, realHours: float}
     */
    public function progress(): array
    {
        $tasks = $this->tasks->filter(fn (Task $task): bool => $task->archived_at === null && ! SprintRules::isRemoved($task->status));
        $done = $tasks->filter(fn (Task $task): bool => SprintRules::isDone($task->status))->count();

        return [
            'done' => $done,
            'total' => $tasks->count(),
            'percent' => $tasks->isEmpty() ? 0 : SprintRules::round($done / $tasks->count() * 100),
            'estimateHours' => round((float) $tasks->sum(fn (Task $task): float => (float) $task->estimate_hours), 2),
            'realHours' => round((float) $tasks->sum(fn (Task $task): float => (float) $task->real_hours), 2),
        ];
    }
}
