<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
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

        Schema::create('portal_admin_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('administrator_id')->index();
            $table->string('action', 64);
            $table->string('subject_id', 64)->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_admin_audits');
        Schema::dropIfExists('portal_access_requests');
    }
};
