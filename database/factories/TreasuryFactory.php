<?php

namespace Database\Factories;

use App\Enums\TreasuryStatus;
use App\Models\Store;
use App\Models\Treasury;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Treasury>
 */
class TreasuryFactory extends Factory
{
    protected $model = Treasury::class;

    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'name' => 'Main Cashbox',
            'currency' => 'EGP',
            'balance' => '0.00',
            'status' => TreasuryStatus::Active,
        ];
    }

    public function frozen(): static
    {
        return $this->state(fn () => ['status' => TreasuryStatus::Frozen]);
    }
}
