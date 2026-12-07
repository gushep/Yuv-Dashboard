<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskChecklistItem>
 */
class TaskChecklistItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['task_id' => Task::factory(), 'body' => fake()->sentence(4), 'done' => false, 'position' => 1];
    }

    public function done(?User $user = null): static
    {
        return $this->state(fn (array $attributes) => ['done' => true, 'done_by' => $user ?? User::factory(), 'done_at' => now()]);
    }
}
