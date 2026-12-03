<?php

namespace Database\Seeders;

use App\Enums\PieceStatus;
use App\Models\Piece;
use App\Models\Store;
use Illuminate\Database\Seeder;

class PieceSeeder extends Seeder
{
    public function run(): void
    {
        $catalog = [
            [
                'code' => 'p1',
                'name' => 'Piece P1',
                'description' => 'Standard inventory piece P1 (12,000 EGP)',
                'price' => '12000.00',
            ],
            [
                'code' => 'p2',
                'name' => 'Piece P2',
                'description' => 'Standard inventory piece P2 (18,000 EGP)',
                'price' => '18000.00',
            ],
        ];

        $stores = Store::whereIn('code', ['a', 'b'])->get();

        foreach ($stores as $store) {
            foreach ($catalog as $item) {
                Piece::firstOrCreate(
                    [
                        'store_id' => $store->id,
                        'code' => $item['code'],
                    ],
                    [
                        'name' => $item['name'],
                        'description' => $item['description'],
                        'price' => $item['price'],
                        'status' => PieceStatus::Available,
                        'sold_at' => null,
                    ]
                );
            }
        }
    }
}
