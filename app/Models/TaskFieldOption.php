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
 * Opção de um campo das tasks (status, tipo, prioridade, planejada), configurável nas Configurações. `board` vazio vale
 * para todos os quadros; com quadro, a opção é só dele (o Funil tem status próprios).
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
     * Opções ativas de um campo num quadro: as do quadro, ou as gerais quando o quadro não tem as suas.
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
    public static function labelsForFields(array $fields, ?TaskBoard $board): array
    {
        $options = self::query()->whereIn('field', $fields)->whereNull('archived_at')
            ->where(function (Builder $query) use ($board): void {
                $query->whereNull('board');
                if ($board !== null) {
                    $query->orWhere('board', $board->value);
                }
            })
            ->orderBy('position')->orderBy('id')->get(['field', 'board', 'label', 'color'])
            ->groupBy(['field', fn (self $option): string => $option->board ?? '']);

        return collect($fields)->mapWithKeys(function (string $field) use ($options, $board): array {
            $groups = $options->get($field);
            $active = $groups?->get($board?->value ?? '') ?? $groups?->get('');

            return [$field => $active?->map(fn (self $option): array => ['label' => (string) $option->label, 'color' => $option->color])->all() ?? []];
        })->all();
    }

    /**
     * O valor vale para o campo no quadro: vazio sempre vale; sem opções cadastradas o campo é texto livre; com opções,
     * só os rótulos ativos (ver labels()).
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
