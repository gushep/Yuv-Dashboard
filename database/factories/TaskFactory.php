<?php

namespace Database\Factories;

use App\Models\Task;
use App\Support\TaskStatuses;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'board' => TaskBoard::Tasks,
            'name' => fake()->sentence(4),
            'status' => TaskStatuses::BACKLOG,
            'type' => 'Melhoria',
            'priority' => 'Média',
            'planned' => 'Planejada',
            'estimate_hours' => fake()->randomElement([2, 4, 8, 16]),
        ];
    }

    public function inBoard(TaskBoard $board): static
    {
        return $this->state(fn (array $attributes) => ['board' => $board]);
    }
}
