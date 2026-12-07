<?php

namespace Database\Factories;

use App\Models\Sprint;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Sprint>
 */
class SprintFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 9999);

        return [
            'number' => $number,
            'name' => "Sprint {$number}",
            'starts_on' => now()->startOfWeek()->toDateString(),
            'ends_on' => now()->startOfWeek()->addDays(11)->toDateString(),
        ];
    }
}
