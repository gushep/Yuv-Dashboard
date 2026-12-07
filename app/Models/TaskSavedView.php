<?php

namespace App\Models;

use App\TaskBoard;
use Database\Factories\TaskSavedViewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Visualização (aba) de um quadro na tela Quadros: modo (Kanban ou tabela), filtros simples e a configuração do quadro
 * (filtro avançado, pessoas, busca, colunas ocultas, agrupamento, ordenação e grupos vazios). Pessoal (só quem criou
 * vê) ou compartilhada (todos do quadro veem; quem pode editar o quadro cria, altera, reordena e exclui).
 *
 * @property TaskBoard $board
 * @property bool $shared
 * @property int $position
 * @property array<string, mixed> $filters
 * @property array<string, mixed>|null $config
 */
#[Fillable(['user_id', 'name', 'board', 'shared', 'position', 'filters', 'config', 'mode'])]
class TaskSavedView extends Model
{
    /** @use HasFactory<TaskSavedViewFactory> */
    use HasFactory;

    /** Modos da tela: quadro Kanban ou lista (tabela). */
    public const MODES = ['board', 'list'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['board' => TaskBoard::class, 'shared' => 'boolean', 'position' => 'integer', 'filters' => 'array', 'config' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
