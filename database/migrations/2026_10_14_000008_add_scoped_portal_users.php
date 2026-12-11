<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('scope_label')->nullable();
            $table->string('provisioned_source', 64)->nullable();
            $table->unsignedBigInteger('provisioned_native_user_id')->nullable();
            $table->unique(['provisioned_source', 'provisioned_native_user_id'], 'portal_provisioned_identity');
        });

        $legacyRoles = ['DEPT HEAD SYSTEM ADMIN', 'DEPARTMENT HEAD SYSTEM ADMIN', 'DEPARTMENT HEAD SYSTEM ADMINISTRATOR'];
        foreach (['users' => 'user_type', 'portal_module_accounts' => 'expected_native_user_type'] as $table => $column) {
            foreach (DB::table($table)->distinct()->pluck($column) as $role) {
                $normalized = preg_replace('/\s+/', ' ', str_replace(['_', '-'], ' ', strtoupper(trim((string) $role))));
                if (in_array($normalized, $legacyRoles, true)) {
                    DB::table($table)->where($column, $role)->update([$column => 'ADMIN']);
                }
            }
        }

        $legacy = DB::table('users')->where('username', 'Gateway.DEPTHEAD')->where('user_type', 'ADMIN')->first();
        if ($legacy) {
            $administrator = DB::table('users')->where('username', 'Gateway.ADMIN')->where('user_type', 'ADMIN')->where('is_active', true)->first();
            if ($administrator) {
                foreach (DB::table('portal_module_accounts')->where('user_id', $legacy->id)->get() as $mapping) {
                    $exists = DB::table('portal_module_accounts')->where('user_id', $administrator->id)->where('source', $mapping->source)->exists();
                    if (! $exists) {
                        DB::table('portal_module_accounts')->where('id', $mapping->id)->update(['user_id' => $administrator->id]);
                    }
                }
                DB::table('portal_module_accounts')->where('user_id', $legacy->id)->delete();
                DB::table('users')->where('id', $legacy->id)->delete();
            } elseif (! DB::table('users')->where('username', 'Gateway.ADMIN')->exists()) {
                DB::table('users')->where('id', $legacy->id)->update(['username' => 'Gateway.ADMIN', 'name' => 'Gateway Administrator']);
            }
        }
    }

    public function down(): void
    {
        // Administrator consolidation preserves no recoverable duplicate account.
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('portal_provisioned_identity');
            $table->dropColumn(['scope_label', 'provisioned_source', 'provisioned_native_user_id']);
        });
    }
};
