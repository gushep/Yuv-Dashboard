<?php

namespace App;

/**
 * Quadros das tasks no Metrics: a demanda entra pelo Funil, é preparada no Backlog e vira task em Tarefas (sprint).
 */
enum TaskBoard: string
{
    case Funnel = 'funil';
    case Backlog = 'backlog';
    case Tasks = 'tarefas';

    public function label(): string
    {
        return match ($this) {
            self::Funnel => 'Funil de Demandas',
            self::Backlog => 'Backlog',
            self::Tasks => 'Tarefas',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $board): array => ['value' => $board->value, 'label' => $board->label()], self::cases());
    }
}
