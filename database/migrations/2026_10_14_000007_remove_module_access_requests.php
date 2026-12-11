<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portal_access_requests')) {
            return;
        }

        // Preserve previously approved central assignments before removing the request workflow.
        DB::table('portal_access_requests')->where('requester_source', 'getms')->where('status', 'approved')
            ->whereIn('card', ['pms', 'nvpdi', 'gac', 'it-asset', 'dealer-concern'])
            ->whereNotNull('native_user_id')->orderBy('id')->each(function ($record) {
                if (DB::table('users')->where('id', $record->requester_id)->exists()) {
                    DB::table('portal_module_accounts')->updateOrInsert(
                        ['user_id' => $record->requester_id, 'source' => $record->card],
                        ['native_user_id' => $record->native_user_id, 'expected_native_user_type' => $record->expected_native_user_type,
                            'match_type' => 'administrator', 'updated_at' => now()]
                    );
                }
            });

        Schema::drop('portal_access_requests');
    }

    public function down(): void
    {
        Schema::create('portal_access_requests', function (Blueprint $table) {
            $table->id();
            $table->string('requester_source', 64);
            $table->string('requester_id', 64);
            $table->string('requester_user_type');
            $table->string('card', 64);
            $table->text('reason');
            $table->string('status', 32)->default('pending')->index();
            $table->string('native_user_id', 64)->nullable();
            $table->string('expected_native_user_type')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['requester_source', 'requester_id', 'card'], 'portal_access_request_identity');
        });
    }
};
