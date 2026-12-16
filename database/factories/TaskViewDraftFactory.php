<?php

namespace Database\Factories;

use App\Models\TaskSavedView;
use App\Models\TaskViewDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskViewDraft>
 */
class TaskViewDraftFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'task_saved_view_id' => TaskSavedView::factory(),
            'mode' => 'list',
            'config' => ['groupBy' => 'status'],
        ];
    }
}
