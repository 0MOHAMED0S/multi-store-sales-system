<?php

namespace Database\Factories;

use App\Enums\PieceStatus;
use App\Models\Piece;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Piece>
 */
class PieceFactory extends Factory
{
    protected $model = Piece::class;

    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'code' => strtolower(fake()->unique()->bothify('p###')),
            'name' => fake()->words(2, true),
            'description' => fake()->sentence(),
            'price' => fake()->randomFloat(2, 1000, 25000),
            'status' => PieceStatus::Available,
            'sold_at' => null,
        ];
    }
}
