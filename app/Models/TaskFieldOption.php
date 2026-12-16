<?php

namespace App\Models;

use App\TaskBoard;
use Database\Factories\TaskFieldOptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Opção de um campo das tasks (status, tipo, prioridade, planejada), configurável nas Configurações. O catálogo é
 * global: as opções com `board` vazio valem para as tasks de qualquer quadro (Funil, Backlog e Tarefas). As antigas
 * opções por quadro ficaram arquivadas (migration 2026_12_15_140000) e não são mais lidas.
 *
 * @property Carbon|null $archived_at
 */
#[Fillable(['field', 'board', 'label', 'color', 'position', 'archived_at'])]
class TaskFieldOption extends Model
{
    /** @use HasFactory<TaskFieldOptionFactory> */
    use HasFactory;

    public const FIELDS = ['status', 'type', 'priority', 'planned'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer', 'archived_at' => 'datetime'];
    }

    /**
     * Opções ativas de um campo, no catálogo global. O quadro é aceito por compatibilidade e não muda o resultado.
     *
     * @return list<array{label: string, color: ?string}>
     */
    public static function labels(string $field, ?TaskBoard $board = null): array
    {
        return self::labelsForFields([$field], $board)[$field];
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, list<array{label: string, color: ?string}>>
     */
    public static function labelsForFields(array $fields, ?TaskBoard $board = null): array
    {
        $options = self::query()->global()->whereIn('field', $fields)->whereNull('archived_at')
            ->orderBy('position')->orderBy('id')->get(['field', 'label', 'color'])->groupBy('field');

        return collect($fields)->mapWithKeys(fn (string $field): array => [
            $field => $options->get($field)?->map(fn (self $option): array => ['label' => (string) $option->label, 'color' => $option->color])->values()->all() ?? [],
        ])->all();
    }

    /**
     * Opções do catálogo global (sem quadro).
     *
     * @param  Builder<self>  $query
     */
    public function scopeGlobal(Builder $query): void
    {
        $query->whereNull('board');
    }

    /**
     * O valor vale para o campo em qualquer quadro: vazio sempre vale; sem opções cadastradas o campo é texto livre; com
     * opções, só os rótulos ativos (ver labels()).
     */
    public static function allows(string $field, ?TaskBoard $board, ?string $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        $labels = array_column(self::labels($field, $board), 'label');

        return $labels === [] || in_array($value, $labels, true);
    }
}
