<?php

namespace Database\Seeders;

use App\Enums\TreasuryStatus;
use App\Models\Store;
use App\Models\Treasury;
use Illuminate\Database\Seeder;

class StoreSeeder extends Seeder
{
    public function run(): void
    {
        $stores = [
            [
                'code' => 'a',
                'name' => 'Store A',
                'currency' => 'EGP',
                'treasury_name' => 'Main Cashbox - Store A',
            ],
            [
                'code' => 'b',
                'name' => 'Store B',
                'currency' => 'EGP',
                'treasury_name' => 'Main Cashbox - Store B',
            ],
        ];

        foreach ($stores as $data) {
            $store = Store::updateOrCreate(
                ['code' => $data['code']],
                [
                    'name' => $data['name'],
                    'currency' => $data['currency'],
                    'is_active' => true,
                ]
            );

            Treasury::firstOrCreate(
                ['store_id' => $store->id],
                [
                    'name' => $data['treasury_name'],
                    'currency' => $store->currency,
                    'balance' => '0.00',
                    'status' => TreasuryStatus::Active,
                ]
            );
        }
    }
}
