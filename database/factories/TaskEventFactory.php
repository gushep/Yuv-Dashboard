<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskEvent>
 */
class TaskEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'field' => 'status',
            'from_value' => 'Backlog',
            'to_value' => 'Em progresso',
            'source' => 'metrics',
            'occurred_at' => now(),
        ];
    }
}
