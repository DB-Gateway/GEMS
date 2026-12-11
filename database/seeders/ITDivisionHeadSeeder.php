<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class ITDivisionHeadSeeder extends Seeder
{
    public function run(): void
    {
        $username = 'Gateway.ITDIVISIONHEAD';

        if (! User::where('username', $username)->exists()) {
            $password = env('GETMS_BOOTSTRAP_PASSWORD');
            if (! is_string($password) || $password === '') {
                throw new RuntimeException('GETMS_BOOTSTRAP_PASSWORD must be set before creating the IT Division Head account.');
            }

            User::create([
                'name' => 'Gateway IT Division Head',
                'username' => $username,
                'email' => 'gateway.itdivisionhead@gateway.local',
                'password' => Hash::make($password),
                'user_type' => 'ITDIVISIONHEAD',
                'is_active' => true,
                'must_change_password' => true,
            ]);
        }

        $this->call(PortalModuleAccountSeeder::class);
    }
}
