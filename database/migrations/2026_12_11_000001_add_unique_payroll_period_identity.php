<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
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

        DB::statement("
            CREATE UNIQUE INDEX hr_payrolls_period_identity_unique
            ON hr_payrolls (period_identity)
        ");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX hr_payrolls_period_identity_unique ON hr_payrolls');
        DB::statement('ALTER TABLE hr_payrolls DROP COLUMN period_identity');
    }
};
