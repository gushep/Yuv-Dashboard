<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskTimeEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskTimeEntry>
 */
class TaskTimeEntryFactory extends Factory
{
    /**
     * Lançamento encerrado de uma hora.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'user_id' => User::factory(),
            'started_at' => now()->subHours(2),
            'stopped_at' => now()->subHour(),
            'seconds' => 3600,
        ];
    }

    /** Cronômetro rodando desde alguns minutos atrás. */
    public function running(int $minutesAgo = 10): static
    {
        return $this->state(fn (array $attributes) => ['started_at' => now()->subMinutes($minutesAgo), 'stopped_at' => null, 'seconds' => 0]);
    }
}
