<?php

namespace Database\Factories;

use App\Models\TaskSavedView;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskSavedView>
 */
class TaskSavedViewFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->words(2, true),
            'board' => null,
            'filters' => ['priority' => 'Alta'],
            'mode' => 'board',
        ];
    }

    /**
     * Visão antiga, de um quadro só (antes da lista única).
     */
    public function onBoard(TaskBoard $board): static
    {
        return $this->state(fn (array $attributes) => ['board' => $board]);
    }

    /**
     * Visão padrão (da equipe): todos enxergam.
     */
    public function shared(int $position = 0): static
    {
        return $this->state(fn (array $attributes) => ['shared' => true, 'position' => $position]);
    }
}
