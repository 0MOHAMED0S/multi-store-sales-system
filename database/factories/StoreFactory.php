<?php

namespace Database\Factories;

use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Store>
 */
class StoreFactory extends Factory
{
    protected $model = Store::class;

    public function definition(): array
    {
        return [
            'code' => strtolower(fake()->unique()->lexify('s??')),
            'name' => 'Store '.fake()->city(),
            'currency' => 'EGP',
            'last_invoice_seq' => 0,
            'is_active' => true,
        ];
    }
}
