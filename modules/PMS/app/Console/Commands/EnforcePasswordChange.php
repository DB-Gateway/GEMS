<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class EnforcePasswordChange extends Command
{
    protected $signature = 'users:enforce-password-change 
                            {--reset-passwords : Reset each user password to their role-specific pattern}
                            {--role= : Limit to a specific role}';

    protected $description = 'Enforce must_change_password = 1 on users and optionally reset passwords to role-specific patterns';

    public function handle(): int
    {
        $role = $this->option('role');
        $resetPasswords = (bool) $this->option('reset-passwords');

        $query = User::withTrashed();
        if ($role) {
            $query->where('role', $role);
        }

        $users = $query->get();
        if ($users->isEmpty()) {
            $this->warn('No users found matching the criteria.');
            return self::SUCCESS;
        }

        $this->info("Processing {$users->count()} users...");

        DB::transaction(function () use ($users, $resetPasswords): void {
            foreach ($users as $user) {
                $user->must_change_password = true;
                if ($resetPasswords) {
                    $user->password = Hash::make(User::defaultPasswordForRole($user->role));
                }
                $user->save();
            }

            AuditLog::record(
                'password_policy_enforced',
                "Enforced must_change_password for {$users->count()} users" . ($resetPasswords ? ' with role-specific password resets.' : '.')
            );
        });

        $this->info("Successfully updated {$users->count()} users.");
        $this->table(
            ['Role', 'Pattern', 'Users Updated'],
            collect(User::ROLES)->map(function ($label, $roleKey) {
                return [
                    $label . " ({$roleKey})",
                    User::defaultPasswordForRole($roleKey),
                    User::withTrashed()->where('role', $roleKey)->count(),
                ];
            })
        );

        return self::SUCCESS;
    }
}
