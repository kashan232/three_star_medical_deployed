<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE hr_payroll_details MODIFY COLUMN type ENUM('allowance', 'deduction', 'commission', 'loan_deduction') NOT NULL");

        if (! Schema::hasColumn('hr_payroll_details', 'loan_id')) {
            Schema::table('hr_payroll_details', function (Blueprint $table) {
                $table->foreignId('loan_id')->nullable()->after('payroll_id')->constrained('hr_loans')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        DB::table('hr_payroll_details')
            ->where('type', 'loan_deduction')
            ->update(['type' => 'deduction']);

        DB::statement("ALTER TABLE hr_payroll_details MODIFY COLUMN type ENUM('allowance', 'deduction', 'commission') NOT NULL");

        if (Schema::hasColumn('hr_payroll_details', 'loan_id')) {
            Schema::table('hr_payroll_details', function (Blueprint $table) {
                $table->dropForeign(['loan_id']);
                $table->dropColumn('loan_id');
            });
        }
    }
};
