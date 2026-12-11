<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->string('previous_inspection_type', 20)->nullable()->after('previous_inspection_remarks');
            $table->date('previous_inspection_start_date')->nullable()->after('previous_inspection_type');
            $table->date('previous_inspection_end_date')->nullable()->after('previous_inspection_start_date');
            $table->string('previous_inspection_start_time', 20)->nullable()->after('previous_inspection_end_date');
            $table->string('previous_inspection_end_time', 20)->nullable()->after('previous_inspection_start_time');
            $table->string('previous_inspection_personnel', 255)->nullable()->after('previous_inspection_end_time');
            $table->timestamp('previous_inspection_completed_at')->nullable()->after('previous_inspection_personnel');
        });
    }

    public function down(): void
    {
        Schema::table('property_requests', function (Blueprint $table) {
            $table->dropColumn([
                'previous_inspection_type',
                'previous_inspection_start_date',
                'previous_inspection_end_date',
                'previous_inspection_start_time',
                'previous_inspection_end_time',
                'previous_inspection_personnel',
                'previous_inspection_completed_at',
            ]);
        });
    }
};
