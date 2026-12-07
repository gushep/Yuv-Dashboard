<?php

namespace Database\Factories;

use App\Models\BoardFieldMapping;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BoardFieldMapping>
 */
class BoardFieldMappingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'from_board' => TaskBoard::Tasks,
            'to_board' => TaskBoard::Backlog,
            'field' => 'status',
            'from_value' => fake()->unique()->word(),
            'to_value' => fake()->word(),
        ];
    }
}
