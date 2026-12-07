<?php

namespace Database\Factories;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BoardColumn>
 */
class BoardColumnFactory extends Factory
{
    /**
     * Coluna personalizada de texto no quadro de Tarefas.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $label = fake()->unique()->words(2, true);

        return [
            'board' => TaskBoard::Tasks,
            'key' => str_replace(' ', '_', $label),
            'label' => ucfirst($label),
            'type' => BoardColumnType::Text,
            'settings' => null,
            'position' => 100,
            'hidden' => false,
            'is_system' => false,
        ];
    }

    /**
     * Coluna com opções (status ou etiquetas).
     *
     * @param  list<string>  $labels
     */
    public function withOptions(BoardColumnType $type, array $labels): static
    {
        return $this->state(fn (): array => [
            'type' => $type,
            'settings' => ['options' => array_map(fn (string $label): array => ['label' => $label, 'color' => '#579bfc'], $labels)],
        ]);
    }
}
