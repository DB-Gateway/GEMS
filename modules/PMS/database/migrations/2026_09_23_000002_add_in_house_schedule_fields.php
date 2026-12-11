<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->string('in_house_personnel')->nullable()->after('in_house_requested_at');
            $table->date('in_house_inspection_start_date')->nullable()->after('in_house_personnel');
            $table->date('in_house_inspection_end_date')->nullable()->after('in_house_inspection_start_date');
            $table->date('in_house_work_order_start_date')->nullable()->after('in_house_work_order_at');
            $table->date('in_house_work_order_end_date')->nullable()->after('in_house_work_order_start_date');
            $table->date('in_house_completion_start_date')->nullable()->after('in_house_completed_at');
            $table->date('in_house_completion_end_date')->nullable()->after('in_house_completion_start_date');
        });
    }

    public function down(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->dropColumn([
                'in_house_personnel',
                'in_house_inspection_start_date',
                'in_house_inspection_end_date',
                'in_house_work_order_start_date',
                'in_house_work_order_end_date',
                'in_house_completion_start_date',
                'in_house_completion_end_date',
            ]);
        });
    }
};
