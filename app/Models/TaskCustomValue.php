<?php

namespace App\Models;

use Database\Factories\TaskCustomValueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Valor de uma coluna personalizada numa task. `value` guarda o valor no formato do tipo da coluna (texto, número,
 * AAAA-MM-DD, rótulo, lista de rótulos, lista de ids de pessoas, sim/não, período {from, to}); value_text e
 * value_number repetem o valor para os filtros (Task::scopeWhereCustom). Valor vazio não tem linha.
 */
#[Fillable(['task_id', 'board_column_id', 'value', 'value_text', 'value_number'])]
class TaskCustomValue extends Model
{
    /** @use HasFactory<TaskCustomValueFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'json', 'value_number' => 'float'];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withTrashed();
    }

    /**
     * @return BelongsTo<BoardColumn, $this>
     */
    public function column(): BelongsTo
    {
        return $this->belongsTo(BoardColumn::class, 'board_column_id');
    }
}
