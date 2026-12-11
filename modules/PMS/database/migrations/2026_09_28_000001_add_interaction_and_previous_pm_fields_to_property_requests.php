<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->boolean('has_been_interacted')->default(false)->index();
            $table->string('previous_assignment_type', 20)->nullable();
            $table->text('previous_priority_remarks')->nullable();
            $table->text('previous_inspection_remarks')->nullable();
        });

        // Mark existing records that have already been interacted with
        DB::table('property_requests')
            ->whereNotNull('inspection_date')
            ->orWhereNotNull('inspection_completed_at')
            ->orWhereNotNull('in_house_inspection_start_date')
            ->orWhereNotNull('in_house_inspection_completed_at')
            ->orWhereNotNull('work_order_start_date')
            ->orWhereNotNull('work_order_completed_at')
            ->orWhereNotNull('completed_at')
            ->orWhere(function ($q) {
                $q->whereNotNull('pm_reviewed_at')
                    ->where('assignment_phase', 'unassigned');
            })
            ->update(['has_been_interacted' => true]);
    }

    public function down(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->dropIndex(['has_been_interacted']);
            $table->dropColumn([
                'has_been_interacted',
                'previous_assignment_type',
                'previous_priority_remarks',
                'previous_inspection_remarks',
            ]);
        });
    }
};
