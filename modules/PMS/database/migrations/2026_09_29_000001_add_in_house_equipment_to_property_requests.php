<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->text('in_house_inspection_equipment')->nullable()->after('in_house_inspection_remarks');
            $table->text('in_house_work_order_equipment')->nullable()->after('in_house_work_order_remarks');
            $table->text('previous_inspection_equipment')->nullable()->after('previous_inspection_completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->dropColumn([
                'in_house_inspection_equipment',
                'in_house_work_order_equipment',
                'previous_inspection_equipment',
            ]);
        });
    }
};
