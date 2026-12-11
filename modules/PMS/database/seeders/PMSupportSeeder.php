<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class PMSupportSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Ensure the single Dial-A user exists
        $dialA = User::whereIn('username', ['dialhandyman', 'dial.handyman'])->first()
            ?? User::where('role', 'dial_a')->first()
            ?? new User;
        $dialA->fill(
            [
                'username' => 'dialhandyman',
                'name' => 'Dial-A',
                'designation' => 'Dial-A / Property Management Support',
                'role' => 'dial_a',
                'is_active' => true,
                'password' => Hash::make(User::defaultPasswordForRole('dial_a')),
            ]
        )->save();

        // 2. Re-assign any existing requests to Dial-A
        \App\Models\PropertyRequest::whereNull('assigned_support_id')
            ->orWhereIn('assigned_support_id', function ($query) use ($dialA) {
                $query->select('id')->from('users')->where('id', '!=', $dialA->id)->whereIn('role', ['pm_support', 'dial_lead', 'handyman']);
            })
            ->update(['assigned_support_id' => $dialA->id]);

        // 3. Remove all Dial Lead, Handyman, and Representative accounts
        User::where('id', '!=', $dialA->id)
            ->where(function ($query) {
                $query->whereIn('username', [
                    'diallead',
                    'pmsupport',
                    'diallead.a',
                    'dialleada',
                    'diallead.b',
                    'dialleadb',
                    'diallead.c',
                    'dialleadc',
                    'diallead.d',
                    'dialleadd',
                    'dial.a1',
                    'diala1',
                    'dial.a2',
                    'diala2',
                    'dial.b1',
                    'dialb1',
                    'dial.b2',
                    'dialb2',
                    'dial.c1',
                    'dialc1',
                    'dial.c2',
                    'dialc2',
                    'dial.handyman',
                    'rep1',
                    'rep2',
                    'rep3',
                ])
                ->orWhereIn('role', ['handyman', 'representative', 'dial_lead']);
            })
            ->delete();
    }
}
