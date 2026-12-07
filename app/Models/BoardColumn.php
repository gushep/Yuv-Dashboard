<?php

namespace App\Models;

use App\BoardColumnType;
use App\TaskBoard;
use Database\Factories\BoardColumnFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Coluna de um quadro. As fixas (is_system) são os campos da própria task: só rótulo, posição e ocultar mudam. As
 * personalizadas guardam o valor em task_custom_values e aparecem no JSON da task em `custom[key]`; nas telas a chave
 * delas é `custom:<key>`. A chave não muda depois de criada (o histórico usa `custom:<key>`).
 *
 * @property TaskBoard $board
 * @property BoardColumnType $type
 * @property array<string, mixed>|null $settings
 * @property Carbon|null $archived_at
 */
#[Fillable(['board', 'key', 'label', 'type', 'settings', 'position', 'hidden', 'archived_at', 'monday_column_id', 'is_system'])]
class BoardColumn extends Model
{
    /** @use HasFactory<BoardColumnFactory> */
    use HasFactory;

    /** Prefixo das colunas personalizadas nas telas e no histórico. */
    public const CUSTOM_PREFIX = 'custom:';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'board' => TaskBoard::class,
            'type' => BoardColumnType::class,
            'settings' => 'array',
            'position' => 'integer',
            'hidden' => 'boolean',
            'archived_at' => 'datetime',
            'is_system' => 'boolean',
        ];
    }

    /**
     * @return HasMany<TaskCustomValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(TaskCustomValue::class);
    }

    /**
     * Colunas do quadro na ordem das telas.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onBoard(Builder $query, TaskBoard|string $board): void
    {
        $query->where('board', $board instanceof TaskBoard ? $board->value : $board)->orderBy('position')->orderBy('id');
    }

    /** Chave usada nas telas: a da coluna fixa ou `custom:<key>`. */
    public function screenKey(): string
    {
        return $this->is_system ? $this->key : self::CUSTOM_PREFIX.$this->key;
    }

    /** Campo do histórico das mudanças de valor desta coluna personalizada. */
    public function historyField(): string
    {
        return self::CUSTOM_PREFIX.$this->key;
    }

    /**
     * Opções (status e etiquetas), na ordem cadastrada.
     *
     * @return list<array{label: string, color: ?string}>
     */
    public function options(): array
    {
        $options = [];
        foreach ((array) ($this->settings['options'] ?? []) as $option) {
            if (is_array($option) && is_string($option['label'] ?? null) && $option['label'] !== '') {
                $options[] = ['label' => $option['label'], 'color' => is_string($option['color'] ?? null) ? $option['color'] : null];
            }
        }

        return $options;
    }
}
