<?php

namespace Database\Factories;

use App\Models\TaskViewPreference;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskViewPreference>
 */
class TaskViewPreferenceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'default_view_id' => null,
            'last_view_id' => null,
        ];
    }
}
