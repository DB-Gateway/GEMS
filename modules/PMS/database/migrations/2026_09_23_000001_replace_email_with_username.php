<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Convert any email values in users table to usernames before renaming the column
        if (Schema::hasColumn('users', 'email')) {
            $users = DB::table('users')->where('email', 'like', '%@%')->get();
            foreach ($users as $user) {
                $username = explode('@', $user->email, 2)[0];
                DB::table('users')->where('id', $user->id)->update(['email' => $username]);
            }

            Schema::table('users', function (Blueprint $table): void {
                $table->renameColumn('email', 'username');
            });
        }

        // 2. Drop email_verified_at if it exists
        if (Schema::hasColumn('users', 'email_verified_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('email_verified_at');
            });
        }

        // 3. Rename email to username in password_reset_tokens if present
        if (Schema::hasTable('password_reset_tokens') && Schema::hasColumn('password_reset_tokens', 'email')) {
            Schema::table('password_reset_tokens', function (Blueprint $table): void {
                $table->renameColumn('email', 'username');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'username')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->renameColumn('username', 'email');
            });
        }

        if (! Schema::hasColumn('users', 'email_verified_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('email_verified_at')->nullable()->after('is_active');
            });
        }

        if (Schema::hasTable('password_reset_tokens') && Schema::hasColumn('password_reset_tokens', 'username')) {
            Schema::table('password_reset_tokens', function (Blueprint $table): void {
                $table->renameColumn('username', 'email');
            });
        }
    }
};
