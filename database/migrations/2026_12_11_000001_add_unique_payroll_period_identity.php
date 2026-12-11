<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('hr_payrolls', 'period_identity')) {
            DB::statement("
                ALTER TABLE hr_payrolls
                ADD COLUMN period_identity VARCHAR(100)
                GENERATED ALWAYS AS (
                    CASE
                        WHEN payroll_type IN ('monthly', 'daily')
                        THEN CONCAT(employee_id, '|', payroll_type, '|', month)
                        ELSE NULL
                    END
                ) VIRTUAL
            ");
        }

        $duplicates = DB::table('hr_payrolls')
            ->select('employee_id', 'payroll_type', 'month')
            ->selectRaw('COUNT(*) AS payroll_count, GROUP_CONCAT(id ORDER BY id) AS payroll_ids')
            ->whereIn('payroll_type', ['monthly', 'daily'])
            ->groupBy('employee_id', 'payroll_type', 'month')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            $duplicateSummary = $duplicates
                ->map(fn ($row) => "employee {$row->employee_id}, {$row->payroll_type}, {$row->month}: payroll IDs {$row->payroll_ids}")
                ->implode('; ');

            throw new \RuntimeException(
                'Cannot add the payroll period unique index while duplicate payrolls exist. Review these records before retrying: '.$duplicateSummary
            );
        }

        if (! $this->hasIndex('hr_payrolls', 'hr_payrolls_period_identity_unique')) {
            DB::statement("
                CREATE UNIQUE INDEX hr_payrolls_period_identity_unique
                ON hr_payrolls (period_identity)
            ");
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('hr_payrolls', 'hr_payrolls_period_identity_unique')) {
            DB::statement('DROP INDEX hr_payrolls_period_identity_unique ON hr_payrolls');
        }

        if (Schema::hasColumn('hr_payrolls', 'period_identity')) {
            DB::statement('ALTER TABLE hr_payrolls DROP COLUMN period_identity');
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        return DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$index]) !== [];
    }
};
