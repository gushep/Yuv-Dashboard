<?php

namespace Database\Factories;

use App\Models\BoardAutomation;
use App\Support\TaskStatuses;
use App\TaskBoard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BoardAutomation>
 */
class BoardAutomationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'board' => TaskBoard::Tasks,
            'name' => fake()->unique()->words(3, true),
            'enabled' => true,
            'trigger' => ['type' => 'status_changed', 'to' => [TaskStatuses::IN_QA], 'on_create' => false],
            'conditions' => [],
            'actions' => [['type' => 'set_field', 'field' => 'priority', 'value' => 'Alta']],
            'position' => 100,
        ];
    }

    public function inBoard(TaskBoard $board): static
    {
        return $this->state(fn (array $attributes) => ['board' => $board]);
    }

    /**
     * @param  array<string, mixed>  $trigger
     */
    public function triggeredBy(array $trigger): static
    {
        return $this->state(fn (array $attributes) => ['trigger' => $trigger]);
    }

    /**
     * @param  list<array<string, mixed>>  $actions
     */
    public function doing(array $actions): static
    {
        return $this->state(fn (array $attributes) => ['actions' => $actions]);
    }
}
