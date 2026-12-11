<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->text('inspection_remarks')->nullable()->after('inspection_completed_at');
            $table->text('work_order_remarks')->nullable()->after('work_order_completed_at');
            $table->text('service_report_remarks')->nullable()->after('service_report_completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->dropColumn([
                'inspection_remarks',
                'work_order_remarks',
                'service_report_remarks',
            ]);
        });
    }
};
