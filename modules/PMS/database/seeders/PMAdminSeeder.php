<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class PMAdminSeeder extends Seeder
{
    public function run(): void
    {
        // Re-running this seeder must preserve an existing account's password and settings.
        $user = User::withTrashed()->whereIn('username', ['pmadmin', 'pm.admin'])->first()
            ?? User::withTrashed()->where('role', 'pm_admin')->first();

        if ($user) {
            if ($user->username !== 'pmadmin') {
                $user->username = 'pmadmin';
                $user->save();
            }
        } else {
            User::create([
                'username' => 'pmadmin',
                'name' => 'PM Admin',
                'designation' => 'Property Management Admin',
                'role' => 'pm_admin',
                'is_active' => true,
                'password' => User::defaultPasswordForRole('pm_admin'),
                'must_change_password' => true,
            ]);
        }
    }
}
