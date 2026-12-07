<?php

namespace App\Models;

use App\TaskBoard;
use Database\Factories\BoardFieldMappingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Correspondência salva entre as opções de um campo (status, tipo, prioridade, planejada) de dois quadros, editada em
 * Configurações e aplicada automaticamente ao mover tasks (TaskBoardMover). `to_value` nulo limpa o campo no destino.
 *
 * @property TaskBoard $from_board
 * @property TaskBoard $to_board
 */
#[Fillable(['from_board', 'to_board', 'field', 'from_value', 'to_value'])]
class BoardFieldMapping extends Model
{
    /** @use HasFactory<BoardFieldMappingFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['from_board' => TaskBoard::class, 'to_board' => TaskBoard::class];
    }

    /**
     * Mapeamentos salvos de um par de quadros, por campo e valor de origem.
     *
     * @return array<string, array<string, ?string>>
     */
    public static function forPair(TaskBoard $from, TaskBoard $to): array
    {
        $map = [];
        foreach (self::query()->where('from_board', $from->value)->where('to_board', $to->value)->get() as $mapping) {
            $map[$mapping->field][$mapping->from_value] = $mapping->to_value;
        }

        return $map;
    }
}
