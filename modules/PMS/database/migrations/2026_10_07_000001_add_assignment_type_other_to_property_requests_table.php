<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('property_requests', 'assignment_type_other')) {
            Schema::table('property_requests', function (Blueprint $table) {
                $table->string('assignment_type_other', 255)->nullable()->after('assignment_type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('property_requests', 'assignment_type_other')) {
            Schema::table('property_requests', function (Blueprint $table) {
                $table->dropColumn('assignment_type_other');
            });
        }
    }
};
