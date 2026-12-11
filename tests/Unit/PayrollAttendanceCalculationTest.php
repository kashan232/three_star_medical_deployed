<?php

namespace Tests\Unit;

use App\Services\AttendanceCalculationService;
use App\Services\PayrollCalculationService;
use App\Models\Hr\Loan;
use PHPUnit\Framework\TestCase;

class PayrollAttendanceCalculationTest extends TestCase
{
    public function test_loan_status_uses_database_supported_values_for_outstanding_balances(): void
    {
        $this->assertSame('approved', Loan::statusForBalance(5000, 10000));
        $this->assertSame('paid', Loan::statusForBalance(10000, 10000));
    }

    public function test_payroll_net_payable_counts_loan_installment_once(): void
    {
        $service = new PayrollCalculationService();

        $this->assertSame(27000.0, $service->calculateNetPayable(40000, 0, 3000, 0, 0, 10000));
    }

    public function test_payroll_net_payable_includes_the_loan_installment_shown_in_details(): void
    {
        $service = new PayrollCalculationService();

        $this->assertSame(19600.0, $service->calculateNetPayable(40000, 0, 0, 0, 0, 20400));
    }

    public function test_regeneration_preserves_saved_loan_deductions_when_loans_are_no_longer_active(): void
    {
        $service = new PayrollCalculationService();
        $payrollData = [
            'gross_salary' => 40000,
            'deductions' => 0,
            'attendance_deductions' => 0,
            'manual_deductions' => 0,
            'carried_forward_deduction' => 0,
            'net_salary' => 40000,
            'deduction_details' => [],
        ];
        $loanSnapshot = [
            ['name' => 'Loan Installment (Loan #10)', 'amount' => 19400, 'type' => 'loan_deduction', 'loan_id' => 10],
            ['name' => 'Loan Installment (Loan #11)', 'amount' => 1000, 'type' => 'loan_deduction', 'loan_id' => 11],
        ];

        $result = $service->preservePayrollLoanDeductionSnapshot($payrollData, $loanSnapshot);
        $loanDetails = array_values(array_filter(
            $result['deduction_details'],
            fn ($detail) => $detail['type'] === 'loan_deduction'
        ));

        $this->assertSame(19600.0, $result['net_salary']);
        $this->assertSame([10, 11], array_column($loanDetails, 'loan_id'));
        $this->assertEquals([19400, 1000], array_column($loanDetails, 'amount'));
    }

    public function test_regeneration_preserves_a_skipped_installment_but_keeps_new_loan_deductions(): void
    {
        $service = new PayrollCalculationService();
        $payrollData = [
            'gross_salary' => 40000,
            'deductions' => 0,
            'attendance_deductions' => 0,
            'manual_deductions' => 0,
            'carried_forward_deduction' => 0,
            'deduction_details' => [
                ['name' => 'Loan Installment (Loan #10)', 'amount' => 19400, 'type' => 'loan_deduction', 'loan_id' => 10],
                ['name' => 'Loan Installment (Loan #12)', 'amount' => 500, 'type' => 'loan_deduction', 'loan_id' => 12],
            ],
        ];
        $loanSnapshot = [
            ['name' => 'Loan Installment (Loan #10) - Skipped', 'amount' => 0, 'type' => 'loan_deduction', 'loan_id' => 10],
        ];

        $result = $service->preservePayrollLoanDeductionSnapshot($payrollData, $loanSnapshot);
        $loanDetails = array_values(array_filter(
            $result['deduction_details'],
            fn ($detail) => $detail['type'] === 'loan_deduction'
        ));

        $this->assertSame(39500.0, $result['net_salary']);
        $this->assertSame([10, 12], array_column($loanDetails, 'loan_id'));
        $this->assertEquals([0, 500], array_column($loanDetails, 'amount'));
    }

    public function test_normal_shift_duration_and_late_and_early_minutes_are_positive(): void
    {
        $service = new AttendanceCalculationService();

        $this->assertEquals(8.0, $service->calculateWorkingHours('09:00', '17:00', '09:00', '17:00'));
        $this->assertSame(10, $service->calculateLateMinutes('2026-03-01 09:20', '09:00', 10, '17:00'));
        $this->assertSame(30, $service->calculateEarlyDepartureMinutes('2026-03-01 16:30', '17:00'));
    }

    public function test_overnight_shift_is_calculated_without_negative_or_false_extra_hours(): void
    {
        $service = new AttendanceCalculationService();

        $this->assertEquals(8.0, $service->calculateWorkingHours('22:00', '06:00', '22:00', '06:00'));
        $this->assertSame(180, $service->calculateLateMinutes('2026-03-02 01:00', '22:00', 0, '06:00'));
        $this->assertSame(30, $service->calculateEarlyDepartureMinutes('2026-03-02 05:30', '06:00', '22:00'));
        $this->assertSame(0, $service->calculateWorkingHours('17:00', '09:00'));
    }
}
