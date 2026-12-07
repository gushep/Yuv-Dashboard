<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskMirrorChange;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskMirrorChange>
 */
class TaskMirrorChangeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'action' => TaskMirrorChange::FIELDS,
            'fields' => ['status'],
        ];
    }

    public function failed(string $error = 'Monday respondeu HTTP 500.'): static
    {
        return $this->state(fn (array $attributes) => ['attempts' => 1, 'last_error' => $error, 'failed_at' => now()]);
    }
}
