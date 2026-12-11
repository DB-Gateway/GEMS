<?php

use App\Models\Dealer;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Update dealers with brandbranch username format (no dots and no dashes)
        $dealerUsers = User::withTrashed()->where('role', 'dealer')->whereNotNull('dealer_id')->get();
        foreach ($dealerUsers as $user) {
            $dealer = Dealer::find($user->dealer_id);
            if ($dealer) {
                $newUsername = Str::slug($dealer->name, '');
                if ($user->username !== $newUsername) {
                    $oldUsername = $user->username;
                    $user->username = $newUsername;
                    $user->saveQuietly();
                    if (Schema::hasTable('password_reset_tokens')) {
                        DB::table('password_reset_tokens')->where('username', $oldUsername)->update(['username' => $newUsername]);
                    }
                }
            }
        }

        // 2. Adjust all other users to remove dots, dashes, and other non-alphanumeric characters
        $allUsers = User::withTrashed()->get();
        foreach ($allUsers as $user) {
            if ($user->role === 'dealer' && $user->dealer_id) {
                continue;
            }

            $cleaned = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $user->username));
            // Specifically adjust known accounts if needed
            if (strcasecmp($user->username, 'IT.admin') === 0 || strcasecmp($user->username, 'it.admin') === 0) {
                $cleaned = 'itadmin';
            } elseif (strcasecmp($user->username, 'dial.handyman') === 0) {
                $cleaned = 'dialhandyman';
            } elseif (strcasecmp($user->username, 'pm.admin') === 0) {
                $cleaned = 'pmadmin';
            } elseif (strcasecmp($user->username, 'pm.manager') === 0) {
                $cleaned = 'pmmanager';
            }

            if ($user->username !== $cleaned && $cleaned !== '') {
                $oldUsername = $user->username;
                $user->username = $cleaned;
                $user->saveQuietly();
                if (Schema::hasTable('password_reset_tokens')) {
                    DB::table('password_reset_tokens')->where('username', $oldUsername)->update(['username' => $cleaned]);
                }
            }
        }
    }

    public function down(): void
    {
        // Keep cleaned usernames
    }
};
