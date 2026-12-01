<?php

namespace Database\Factories;

use App\Models\MondayItemComment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MondayItemComment>
 */
class MondayItemCommentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monday_update_id' => (string) fake()->unique()->numberBetween(1_000_000, 9_999_999),
            'board_id' => '123',
            'item_id' => '901',
            'creator_id' => '7',
            'author_name' => fake()->name(),
            'body' => fake()->sentence(),
            'posted_at' => now()->subMinutes(5),
            'notified_at' => null,
        ];
    }
}
