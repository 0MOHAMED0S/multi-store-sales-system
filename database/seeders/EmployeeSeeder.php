<?php

namespace Database\Seeders;

use App\Enums\EmployeeRole;
use App\Models\ApiToken;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class EmployeeSeeder extends Seeder
{
    public function run(): void
    {
        $stores = Store::whereIn('code', ['a', 'b'])->get()->keyBy('code');

        $employees = [
            [
                'store_code' => 'a',
                'employee_code' => 'EMP-A1',
                'name' => 'Ahmed Cashier (Store A)',
                'email' => 'cashier.a@pos.test',
                'role' => EmployeeRole::Cashier,
                'dev_token' => 'token-store-a-cashier',
            ],
            [
                'store_code' => 'a',
                'employee_code' => 'EMP-A2',
                'name' => 'Sara Manager (Store A)',
                'email' => 'manager.a@pos.test',
                'role' => EmployeeRole::Manager,
                'dev_token' => 'token-store-a-manager',
            ],
            [
                'store_code' => 'b',
                'employee_code' => 'EMP-B1',
                'name' => 'Omar Cashier (Store B)',
                'email' => 'cashier.b@pos.test',
                'role' => EmployeeRole::Cashier,
                'dev_token' => 'token-store-b-cashier',
            ],
            [
                'store_code' => 'b',
                'employee_code' => 'EMP-B2',
                'name' => 'Mona Manager (Store B)',
                'email' => 'manager.b@pos.test',
                'role' => EmployeeRole::Manager,
                'dev_token' => 'token-store-b-manager',
            ],
        ];

        $defaultPasswordHash = Hash::make('password');

        foreach ($employees as $data) {
            $store = $stores->get($data['store_code']);
            if (! $store) {
                continue;
            }

            $user = User::updateOrCreate(
                ['email' => $data['email']],
                [
                    'store_id' => $store->id,
                    'employee_code' => $data['employee_code'],
                    'name' => $data['name'],
                    'password' => $defaultPasswordHash,
                    'role' => $data['role'],
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]
            );

            if (app()->environment(['local', 'testing'])) {
                ApiToken::updateOrCreate(
                    ['token' => hash('sha256', $data['dev_token'])],
                    [
                        'user_id' => $user->id,
                        'name' => 'seeded-dev-token',
                        'abilities' => ['*'],
                        'expires_at' => null,
                    ]
                );
            }
        }
    }
}
