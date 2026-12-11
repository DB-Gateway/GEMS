<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->timestamp('in_house_inspection_completed_at')->nullable()->after('in_house_inspection_end_date');
            $table->text('in_house_inspection_remarks')->nullable()->after('in_house_inspection_completed_at');
            $table->timestamp('in_house_work_order_completed_at')->nullable()->after('in_house_work_order_end_date');
            $table->text('in_house_work_order_remarks')->nullable()->after('in_house_work_order_completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->dropColumn([
                'in_house_inspection_completed_at',
                'in_house_inspection_remarks',
                'in_house_work_order_completed_at',
                'in_house_work_order_remarks',
            ]);
        });
    }
};
