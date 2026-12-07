<?php

namespace Database\Factories;

use App\Models\CardAttachment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CardAttachment>
 */
class CardAttachmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'item_id' => (string) fake()->numberBetween(1000, 999999),
            'path' => fake()->uuid().'.pdf',
            'name' => 'laudo.pdf',
            'size' => fake()->numberBetween(1, 100000),
        ];
    }
}
