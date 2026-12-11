<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $bootstrapPassword = env('GETMS_BOOTSTRAP_PASSWORD');

        if (! is_string($bootstrapPassword) || $bootstrapPassword === '') {
            throw new RuntimeException('GETMS_BOOTSTRAP_PASSWORD must be set before seeding portal users.');
        }

        $accounts = [
            ['name' => 'Gateway Administrator', 'username' => 'Gateway.ADMIN', 'user_type' => 'ADMIN'],
            ['name' => 'Gateway IT Manager', 'username' => 'Gateway.ITMANAGER', 'user_type' => 'ITMANAGER'],
            ['name' => 'Gateway IT Division Head', 'username' => 'Gateway.ITDIVISIONHEAD', 'user_type' => 'ITDIVISIONHEAD'],
            ['name' => 'Gateway GM', 'username' => 'Gateway.GM', 'user_type' => 'GM'],
            ['name' => 'Gateway GRM', 'username' => 'Gateway.GRM', 'user_type' => 'GRM'],
            ['name' => 'Gateway BOM', 'username' => 'Gateway.BOM', 'user_type' => 'BOM'],
            ['name' => 'Gateway PM Manager', 'username' => 'Gateway.PMMANAGER', 'user_type' => 'PM MANAGER'],
            ['name' => 'Gateway Dial-A', 'username' => 'Gateway.DIALA', 'user_type' => 'DIAL-A'],
        ];

        foreach ($accounts as $account) {
            $user = User::firstOrNew(['username' => $account['username']]);

            $user->fill([
                'name' => $account['name'],
                'email' => strtolower($account['username']).'@gateway.local',
                'user_type' => $account['user_type'],
                'is_active' => true,
            ]);

            if (! $user->exists) {
                $user->password = Hash::make($bootstrapPassword);
                $user->must_change_password = true;
            }

            $user->save();
        }

        $this->call(PortalModuleAccountSeeder::class);
        $this->call(PortalScopedUserSeeder::class);
    }
}
