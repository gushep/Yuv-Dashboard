<?php

namespace App\Models;

use App\TaskBoard;
use Database\Factories\TaskSavedViewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Visualização (aba) da lista única da tela Tarefas: modo (Kanban ou tabela), filtros simples e a configuração (filtro
 * avançado, pessoas, busca, colunas ocultas, agrupamento, ordenação e grupos vazios). Pessoal (só quem criou vê e
 * altera) ou padrão, da equipe (`shared`: todos veem; só quem tem "Gerenciar visões padrão" cria, altera, reordena e
 * exclui). `board` ficou só nas visões antigas: as atuais valem para a lista inteira (null) e filtram o quadro pela
 * condição "Quadro" do filtro avançado.
 *
 * @property TaskBoard|null $board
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

    /**
     * Ajustes não salvos que cada pessoa fez nesta visão.
     *
     * @return HasMany<TaskViewDraft, $this>
     */
    public function drafts(): HasMany
    {
        return $this->hasMany(TaskViewDraft::class);
    }
}
