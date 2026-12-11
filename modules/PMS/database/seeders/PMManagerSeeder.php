<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class PMManagerSeeder extends Seeder
{
    public function run(): void
    {
        // 1. NCR PM Manager (propertymanagement)
        $ncrManager = User::withTrashed()->whereIn('username', ['propertymanagement', 'pmmanager', 'pm.manager'])->first()
            ?? User::withTrashed()->where('role', 'pm_manager')->where(function ($q) {
                $q->whereNull('area')->orWhereIn('area', ['NCR', 'Metro Manila', 'Luzon']);
            })->first()
            ?? new User;

        $ncrManager->forceFill(
            [
                'username' => 'propertymanagement',
                'name' => 'Property Management',
                'designation' => 'Property Management Manager - NCR',
                'role' => 'pm_manager',
                'area' => 'NCR',
                'is_active' => true,
                'password' => Hash::make(User::defaultPasswordForRole('pm_manager')),
                'remember_token' => null,
                'deleted_at' => null,
            ]
        )->save();

        // 2. VisMin PM Manager (propertymanagement.vismin)
        $visminManager = User::withTrashed()->whereIn('username', [
            'propertymanagement.vismin',
            'propertymanagementvismin',
            'pmmanager.visayas',
            'pmmanagervisayas',
        ])->first() ?? new User;

        $visminManager->forceFill(
            [
                'username' => 'propertymanagement.vismin',
                'name' => 'Property Management (VisMin)',
                'designation' => 'Property Management Manager - VISMIN',
                'role' => 'pm_manager',
                'area' => 'VISMIN',
                'is_active' => true,
                'password' => Hash::make(User::defaultPasswordForRole('pm_manager')),
                'remember_token' => null,
                'deleted_at' => null,
            ]
        )->save();
    }
}
