<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hr_salary_structures') && !Schema::hasColumn('hr_salary_structures', 'branch_id')) {
            Schema::table('hr_salary_structures', function (Blueprint $table) {
                $table->unsignedBigInteger('branch_id')->nullable()->after('id');
                $table->index('branch_id');
            });

            // Assign existing templates to branch 1 (Lahore)
            DB::table('hr_salary_structures')
                ->whereNull('branch_id')
                ->update(['branch_id' => 1]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('hr_salary_structures') && Schema::hasColumn('hr_salary_structures', 'branch_id')) {
            Schema::table('hr_salary_structures', function (Blueprint $table) {
                $table->dropIndex(['branch_id']);
                $table->dropColumn('branch_id');
            });
        }
    }
};
