<?php

namespace App\Models;

use App\TaskBoard;
use Database\Factories\BoardAutomationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Automação de um quadro, como as do Monday: quando o gatilho acontece numa task do quadro e as condições batem, as
 * ações rodam (BoardAutomationEngine). Gatilhos, condições e ações ficam em JSON no formato do BoardAutomationCatalog.
 *
 * @property TaskBoard $board
 * @property array{type: string, field?: string, from?: mixed, to?: mixed, on_create?: bool, user_id?: int|null} $trigger
 * @property list<array{field: string, operator: string, value?: mixed}> $conditions
 * @property list<array<string, mixed>> $actions
 * @property Carbon|null $last_run_at
 */
#[Fillable(['board', 'name', 'enabled', 'trigger', 'conditions', 'actions', 'position', 'created_by', 'runs_count', 'last_run_at'])]
class BoardAutomation extends Model
{
    /** @use HasFactory<BoardAutomationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'board' => TaskBoard::class,
            'enabled' => 'boolean',
            'trigger' => 'array',
            'conditions' => 'array',
            'actions' => 'array',
            'position' => 'integer',
            'runs_count' => 'integer',
            'last_run_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<TaskAutomationRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(TaskAutomationRun::class, 'automation_id');
    }
}
