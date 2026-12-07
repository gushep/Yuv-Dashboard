<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskAttachment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskAttachment>
 */
class TaskAttachmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['task_id' => Task::factory(), 'name' => 'evidencia.txt', 'mime' => 'text/plain', 'size' => 5, 'data' => 'teste'];
    }
}
