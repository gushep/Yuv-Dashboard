<?php

namespace Database\Factories;

use App\Models\TaskFieldOption;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskFieldOption>
 */
class TaskFieldOptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['field' => 'status', 'board' => null, 'label' => fake()->unique()->word(), 'position' => 0];
    }
}
