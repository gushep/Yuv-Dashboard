<?php

namespace Database\Factories;

use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\TaskCustomValue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskCustomValue>
 */
class TaskCustomValueFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $text = fake()->sentence(3);

        return [
            'task_id' => Task::factory(),
            'board_column_id' => BoardColumn::factory(),
            'value' => $text,
            'value_text' => $text,
            'value_number' => null,
        ];
    }
}
