<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
// use App\Jobs\Hr\GenerateMonthlyPayrollJob;
// use App\Jobs\Hr\GenerateDailyPayrollJob;
use App\Models\Hr\Attendance;
use App\Models\Hr\Employee;
use App\Models\Hr\Loan;
use App\Models\Hr\Payroll;
use App\Models\Account;
use App\Models\AccountHead;
use App\Models\Branch;
use App\Models\Sale;
use App\Models\VoucherMaster;
use App\Services\PayrollCalculationService;
use App\Services\VoucherService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;

class PayrollController extends Controller
{
    protected $payrollService;

    public function __construct(PayrollCalculationService $payrollService)
    {
        $this->payrollService = $payrollService;
    }

    /**
     * Display paginated payrolls with filters
     */
    public function index(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.view')) {
            abort(403, 'Unauthorized action.');
        }

        $availableMonths = Payroll::select('month')->distinct()->orderBy('month', 'desc')->pluck('month');
        $selectedMonth = $request->input('month', '');
        $branchId = auth()->user()?->getBranchId();

        $query = Payroll::with(['employee.designation', 'employee.department'])
            ->when($branchId, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->branchScoped($branchId)));

        // Apply filters
        if ($request->filled('type')) {
            $query->where('payroll_type', $request->type);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('month')) {
            $query->where('month', $request->month);
        }

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->employee_id);
        }

        $payrolls = $query->latest()->paginate(50);
        $employees = Employee::branchScoped($branchId)->get();
        [$cashAccounts, $bankAccounts] = $this->getPaymentAccounts($branchId);
        
        $activeTab = $request->type ?? 'all';

        return view('hr.payroll.index', compact('payrolls', 'employees', 'availableMonths', 'selectedMonth', 'cashAccounts', 'bankAccounts'))->with('activeTab', $activeTab);
    }

    /**
     * Show monthly payrolls only
     */
    public function monthly(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.view')) {
            abort(403, 'Unauthorized action.');
        }

        $availableMonths = Payroll::monthly()->select('month')->distinct()->orderBy('month', 'desc')->pluck('month');
        $selectedMonth = $request->input('month', '');
        $branchId = auth()->user()?->getBranchId();

        $query = Payroll::with(['employee.designation', 'employee.department'])
            ->monthly()
            ->when($branchId, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->branchScoped($branchId)));

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('month')) {
            $query->where('month', $request->month);
        }

        $payrolls = $query->latest()->paginate(50);

        // Show employees eligible for monthly payroll using scope
        $employees = Employee::forMonthlyPayroll()
            ->branchScoped($branchId)
            ->with('activeSalaryStructure', 'designation', 'department')
            ->get();

        [$cashAccounts, $bankAccounts] = $this->getPaymentAccounts($branchId);

        return view('hr.payroll.index', compact('payrolls', 'employees', 'availableMonths', 'selectedMonth', 'cashAccounts', 'bankAccounts'))->with('activeTab', 'monthly');
    }

    /**
     * Show daily payrolls only
     */
    public function daily(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.view')) {
            abort(403, 'Unauthorized action.');
        }

        $availableMonths = Payroll::daily()->select('month')->distinct()->orderBy('month', 'desc')->pluck('month');
        $selectedMonth = $request->input('month', '');
        $branchId = auth()->user()?->getBranchId();

        $query = Payroll::with(['employee.designation', 'employee.department'])
            ->daily()
            ->when($branchId, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->branchScoped($branchId)));

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('month')) {
            $query->where('month', $request->month);
        }

        $payrolls = $query->latest()->paginate(50);

        // Show employees eligible for daily payroll using scope
        $employees = Employee::forDailyPayroll()
            ->branchScoped($branchId)
            ->with('activeSalaryStructure', 'designation', 'department')
            ->get();

        [$cashAccounts, $bankAccounts] = $this->getPaymentAccounts($branchId);

        return view('hr.payroll.index', compact('payrolls', 'employees', 'availableMonths', 'selectedMonth', 'cashAccounts', 'bankAccounts'))->with('activeTab', 'daily');
    }

    /**
     * Helper to fetch active cash and bank accounts
     */
    protected function getPaymentAccounts(?int $branchId = null): array
    {
        $cashAccounts = Account::where('status', 1)
            ->where(fn($q) => $q->whereNull('is_active')->orWhere('is_active', 1))
            ->where(function($q) {
                $q->whereHas('head', fn($h) => $h->where('name', 'like', '%cash%'))
                  ->orWhere('title', 'like', '%cash%')
                  ->orWhere('account_code', 'like', '1-02-040%');
            })
            ->when($branchId, fn($q) => $q->where(function($b) use ($branchId) {
                $b->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->get();

        $bankAccounts = Account::where('status', 1)
            ->where(fn($q) => $q->whereNull('is_active')->orWhere('is_active', 1))
            ->where(function($q) {
                $q->whereHas('head', fn($h) => $h->where('name', 'like', '%bank%'))
                  ->orWhere('title', 'like', '%bank%')
                  ->orWhere('account_code', 'like', '1-02-052%');
            })
            ->when($branchId, fn($q) => $q->where(function($b) use ($branchId) {
                $b->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->get();

        return [$cashAccounts, $bankAccounts];
    }

    /**
     * Get detailed payroll breakdown
     */
    public function details($id)
    {
        try {
            if (! auth()->user()->can('hr.payroll.view')) {
                return response()->json(['error' => 'Unauthorized action.'], 403);
            }

            $payroll = $id instanceof Payroll 
                ? $id->loadMissing(['employee.designation', 'employee.activeSalaryStructure', 'details', 'reviewer', 'sale.customer_relation']) 
                : Payroll::with(['employee.designation', 'employee.activeSalaryStructure', 'details', 'reviewer', 'sale.customer_relation'])->findOrFail($id);

            $employee = $payroll->employee;
            if (!$employee) {
                return response()->json(['error' => 'Employee details not found for this payroll record.'], 404);
            }

            // Get salary structure information
            $salaryStructure = $employee->activeSalaryStructure ?? $employee->salaryStructure;
            $structureInfo = [
                'salary_type' => $salaryStructure->salary_type ?? 'salary',
                'use_daily_wages' => $salaryStructure->use_daily_wages ?? false,
                'daily_wages' => $salaryStructure->daily_wages ?? 0,
                'base_salary' => $salaryStructure->base_salary ?? 0,
                'commission_percentage' => $salaryStructure->commission_percentage ?? 0,
            ];

            // Format payroll period based on type
            $payrollPeriod = $this->formatPayrollPeriod($payroll);

            // Get allowance and arrear details
            $allowanceDetails = $payroll->details()->whereIn('type', ['allowance', 'arrear'])->get()->map(function ($detail) {
                return [
                    'name' => $detail->name,
                    'amount' => $detail->amount,
                    'description' => $detail->description,
                    'type' => $detail->type,
                    'calculation_type' => $detail->description ? 'fixed' : 'fixed',
                ];
            });

            // Get deduction details (non-attendance)
            $deductionDetails = $payroll->details()->whereIn('type', ['deduction', 'loan_deduction'])->get()->map(function ($detail) {
                return [
                    'name' => $detail->name,
                    'amount' => $detail->amount,
                    'description' => $detail->description,
                    'type' => $detail->type,
                ];
            });

            // Get commission details
            $commissionDetails = $payroll->details()->where('type', 'commission')->get()->map(function ($detail) {
                $isJson = is_string($detail->description) && is_array(json_decode($detail->description, true)) && (json_last_error() === JSON_ERROR_NONE);
                $meta = $isJson ? json_decode($detail->description, true) : ['text_desc' => $detail->description];
                
                return [
                    'name' => $detail->name,
                    'amount' => $detail->amount,
                    'description' => $detail->description,
                    'meta' => $meta,
                ];
            });

            // Get attendance breakdown for the payroll period
            $attendanceBreakdown = $this->getAttendanceBreakdown($payroll);

            // Calculate assigned and worked hours
            $assignedHours = 0;
            $workedHours = 0;
            $lateEarlyMinutes = 0;
            $extraHours = 0;

            if ($payroll->payroll_type === 'monthly' && $attendanceBreakdown['has_data']) {
                $startDate = Carbon::parse($payroll->month.'-01')->startOfMonth();
                $endDate = Carbon::parse($payroll->month.'-01')->endOfMonth();
                
                // Total working days * shift hours (default to 8 or get from shift)
                $shift = $payroll->employee->shift;
                $shiftHoursPerDay = 8; // default
                if ($shift && $shift->start_time && $shift->end_time) {
                    $shiftHoursPerDay = $this->calculateShiftHours($shift->start_time, $shift->end_time);
                }
                
                $assignedHours = $attendanceBreakdown['total_working_days'] * $shiftHoursPerDay;
                
                // Sum worked hours from attendance records
                $workedHours = Attendance::where('employee_id', $payroll->employee_id)
                    ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                    ->with('employee.shift')
                    ->get()
                    ->sum(fn ($attendance) => max(0, (float) $attendance->total_hours));
                    
                $lateEarlyMinutes = ($attendanceBreakdown['late_minutes_total'] ?? 0) + ($attendanceBreakdown['early_minutes_total'] ?? 0);
                $extraHours = max(0, $workedHours - $assignedHours);
            } elseif ($payroll->payroll_type === 'daily' && $attendanceBreakdown['has_data']) {
                $shift = $payroll->employee->shift;
                $shiftHoursPerDay = 8;
                if ($shift && $shift->start_time && $shift->end_time) {
                    $shiftHoursPerDay = $this->calculateShiftHours($shift->start_time, $shift->end_time);
                }
                $assignedHours = $shiftHoursPerDay;
                
                $attendance = Attendance::where('employee_id', $payroll->employee_id)
                    ->where('date', $payroll->month)
                    ->first();
                $workedHours = $attendance->total_hours ?? 0;
                $lateEarlyMinutes = ($attendance->late_minutes ?? 0) + ($attendance->early_leave_minutes ?? 0);
                $extraHours = max(0, $workedHours - $assignedHours);
            }

            // Patterns for ERP Modal
            $lateMinutes = $attendanceBreakdown['late_minutes_total'] ?? 0;
            if ($payroll->payroll_type === 'daily' && isset($attendance)) {
                $lateMinutes = $attendance->late_minutes ?? 0;
            }

            $attendanceTimePattern = sprintf("%02d | %02d | %02d", $assignedHours, $workedHours, $lateMinutes);
            $attendanceSummaryPattern = sprintf("%02d | %02d | %02d", $assignedHours, $workedHours, $lateEarlyMinutes);
            $extraTimePattern = sprintf("%02d | %02d | %02d", $assignedHours + $extraHours, $workedHours, $extraHours);

            // Commission metrics — always compute live for monthly commission payrolls
            $commissionMetrics = null;
            $liveCommissionDetails = [];

            if ($payroll->sale_id && $payroll->sale) {
                // Single-sale commission (commission-type payroll)
                $sale = $payroll->sale;
                $totalCommission = floatval($sale->total_commission);
                $paidSoFar = floatval($sale->commission_paid);
                $currentCommission = floatval($payroll->commission);
                $remaining = max(0, $totalCommission - ($paidSoFar + $currentCommission));

                $customerPaid = DB::table('customer_payments')->where('sale_id', $sale->id)->sum('amount');
                $saleTotal = floatval($sale->total_net);
                $paymentRatio = $saleTotal > 0 ? min(100, ($customerPaid / $saleTotal) * 100) : 0;

                $commissionMetrics = [
                    'total_commission'   => $totalCommission,
                    'paid_so_far'        => $paidSoFar,
                    'current_commission' => $currentCommission,
                    'remaining_commission' => $remaining,
                    'customer_paid_total' => $customerPaid,
                    'sale_total'         => $saleTotal,
                    'payment_ratio'      => round($paymentRatio, 1) . '%',
                    'customer_name'      => $sale->customer_relation->name ?? 'N/A',
                ];
            } elseif ($payroll->payroll_type === 'monthly' && in_array($salaryStructure?->salary_type ?? '', ['commission', 'both'])) {
                // Monthly payroll — manually compute live commission for ALL sales to show metrics
                $allSales = \App\Models\Sale::where('employee_id', $employee->id)->where('total_net', '>', 0)->get();

                $aggSaleTotal  = 0;
                $aggMaxComm    = 0;
                $aggCustPaid   = 0;
                $aggRemaining  = 0;
                $liveTotalComm = 0;

                foreach ($allSales as $sale) {
                    $saleTotal            = floatval($sale->total_net);
                    $maxCommission        = floatval($sale->total_commission);
                    $alreadyPaid          = floatval($sale->commission_paid);

                    if ($maxCommission <= 0) {
                        if ($salaryStructure && $salaryStructure->commission_tiers && count($salaryStructure->commission_tiers) > 0) {
                            $maxCommission = $salaryStructure->calculateTieredCommission($saleTotal);
                        } elseif ($salaryStructure && $salaryStructure->commission_percentage > 0) {
                            $maxCommission = ($saleTotal * $salaryStructure->commission_percentage) / 100;
                        }
                    }

                    if ($maxCommission <= 0) {
                        continue;
                    }

                    // Compute payments for this sale up to the end of payroll month
                    $endOfMonth = \Carbon\Carbon::parse($payroll->month . '-01')->endOfMonth()->format('Y-m-d');
                    
                    $posPaid = max(0, floatval($sale->cash) + floatval($sale->card) - max(0, floatval($sale->change)));
                    
                    $totalPaymentsOnSale = $posPaid + DB::table('customer_payments')
                        ->where('sale_id', $sale->id)
                        ->where('payment_date', '<=', $endOfMonth)
                        ->sum('amount');

                    $paymentRatio = $saleTotal > 0 ? min(1, $totalPaymentsOnSale / $saleTotal) : 0;
                    $earnedSoFar = round($paymentRatio * $maxCommission, 2);
                    $newCommission = max(0, $earnedSoFar - $alreadyPaid);
                    $remaining = max(0, $maxCommission - ($alreadyPaid + $newCommission));

                    $aggSaleTotal += $saleTotal;
                    $aggMaxComm   += $maxCommission;
                    $aggCustPaid  += $totalPaymentsOnSale;
                    $aggRemaining += $remaining;
                    $liveTotalComm += $newCommission;

                    $liveCommissionDetails[] = [
                        'name'        => "Sale #{$sale->invoice_no}",
                        'amount'      => $newCommission,
                        'description' => "Sale {$sale->invoice_no}: " . number_format($saleTotal, 2) . " total",
                        'meta'        => [
                            'sale_total'           => $saleTotal,
                            'max_commission'       => $maxCommission,
                            'customer_paid_total'  => $totalPaymentsOnSale,
                            'paid_so_far'          => $alreadyPaid,
                            'current_commission'   => $newCommission,
                            'remaining_commission' => $remaining,
                            'text_desc'            => "Sale {$sale->invoice_no}: " . number_format($saleTotal, 2) . " total, " . round($paymentRatio * 100, 1) . "% paid",
                        ],
                    ];
                }

                $commissionMetrics = [
                    'is_aggregated'      => true,
                    'total_commission'   => $aggMaxComm,
                    'paid_so_far'        => max(0, $aggMaxComm - $aggRemaining - $liveTotalComm),
                    'current_commission' => floatval($payroll->commission) + $liveTotalComm, // Use saved database value + any new unpaid live commission
                    'remaining_commission' => $aggRemaining,
                    'customer_paid_total' => $aggCustPaid,
                    'sale_total'         => $aggSaleTotal,
                    'payment_ratio'      => $aggSaleTotal > 0 ? round(($aggCustPaid / $aggSaleTotal) * 100, 1) . '%' : 'N/A',
                    'customer_name'      => 'Multiple Sales (' . count($liveCommissionDetails) . ')',
                ];

            } elseif ($payroll->commission > 0) {
                $commissionMetrics = [
                    'is_aggregated'      => true,
                    'total_commission'   => $payroll->commission,
                    'paid_so_far'        => 'N/A',
                    'current_commission' => $payroll->commission,
                    'remaining_commission' => 'Check Ledger',
                    'customer_paid_total' => 'N/A',
                    'sale_total'         => 'N/A',
                    'payment_ratio'      => 'Multiple Sales',
                    'customer_name'      => 'Aggregated Sales Commission',
                ];
            }

            // Loan information & calculation
            $loanPayments = \App\Models\Hr\LoanPayment::where('payroll_id', $payroll->id)->get();
            $loanDetails = $payroll->details()->where('type', 'loan_deduction')->get();
            $loanDeductionLines = $this->payrollService->getPayrollLoanDeductionDetails($payroll);
            $loanDeductionAmount = (float) collect($loanDeductionLines)->sum('amount');
            $loanPayment = $loanPayments->first();
            $loanDetail = $loanDetails->first();
            $loanLine = collect($loanDeductionLines)->first(fn ($line) => (float) $line['amount'] > 0);
            $loanId = $loanLine['loan_id'] ?? null;
            $activeLoan = $loanDetail?->loan ?? $loanPayment?->loan ?? ($loanId ? \App\Models\Hr\Loan::find($loanId) : null);
            $installmentNumber = 1;
            $totalInstallments = null;
            $installmentLabel = 'Loan Installment';

            if ($activeLoan) {
                $paidCount = \App\Models\Hr\LoanPayment::where('loan_id', $activeLoan->id)->count();
                $installmentNumber = max(1, $activeLoan->installments_paid + ($payroll->status === 'paid' ? 0 : ($loanDeductionAmount > 0 ? 1 : 0)));
                if ($paidCount > 0 && $payroll->status === 'paid') {
                    $installmentNumber = $paidCount;
                }
                $totalInstallments = $activeLoan->total_installments;
                $installmentLabel = "Installment #{$installmentNumber}" . ($totalInstallments ? " of {$totalInstallments}" : "");
            }

            $fixedDeductions = (float) $payroll->deductions;
            if ($payroll->payroll_type === 'daily') {
                $fixedDeductions = max(0, $fixedDeductions - $loanDeductionAmount);
                $payroll->setAttribute('deductions', $fixedDeductions);
            }

            $netPayable = (float) $payroll->net_salary;
            if ($payroll->canMarkPaid()) {
                $netPayable = $this->payrollService->calculateNetPayable(
                    (float) $payroll->gross_salary,
                    $fixedDeductions,
                    (float) $payroll->attendance_deductions,
                    (float) $payroll->manual_deductions,
                    (float) $payroll->carried_forward_deduction,
                    $loanDeductionAmount
                );
                $payroll->setAttribute('net_salary', $netPayable);
            }
            $totalDeductions = max(0, (float) $payroll->gross_salary - $netPayable);

            $loanInfo = null;
            if ($activeLoan || $loanDeductionAmount > 0) {
                $loanInfo = [
                    'id'                     => $activeLoan?->id,
                    'loan_type'              => $activeLoan?->loan_type ?? 'salary_deduction',
                    'type_label'             => $activeLoan?->type_label ?? 'Salary Deduction',
                    'amount'                 => $loanDeductionAmount,
                    'loan_total_amount'      => $activeLoan?->amount ?? 0,
                    'paid_amount'            => $activeLoan?->paid_amount ?? 0,
                    'remaining_amount'       => $activeLoan?->remaining_amount ?? 0,
                    'monthly_installment'    => $activeLoan?->monthly_installment ?? $loanDeductionAmount,
                    'total_installments'     => $totalInstallments,
                    'installment_number'     => $installmentNumber,
                    'installment_label'      => $installmentLabel,
                    'installments_paid'      => $activeLoan?->installments_paid ?? 0,
                    'remaining_installments' => $activeLoan?->remaining_installments ?? 0,
                    'progress_percentage'    => $activeLoan?->progress_percentage ?? 0,
                    'expected_end_month'     => $activeLoan?->expected_end_month,
                    'is_overdue'             => $activeLoan?->is_overdue ?? false,
                ];
            }

            // Fetch payment accounts for modal payment panel
            $branchId = auth()->user()?->getBranchId();
            [$cashAccounts, $bankAccounts] = $this->getPaymentAccounts($branchId);

            return response()->json([
                'payroll' => $payroll,
                'payroll_period' => $payrollPeriod,
                'structure_info' => $structureInfo,
                'commission_metrics' => $commissionMetrics,
                'breakdown' => [
                    'earnings' => [
                        'basic_salary' => $payroll->basic_salary,
                        'allowances' => $payroll->allowances,
                        'manual_allowances' => $payroll->manual_allowances,
                        'commission' => $payroll->commission,
                        'total' => $payroll->gross_salary,
                    ],
                    'deductions' => [
                        'fixed_deductions' => $fixedDeductions,
                        'attendance_deductions' => $payroll->attendance_deductions,
                        'carried_forward' => $payroll->carried_forward_deduction,
                        'carried_forward_to_next' => $payroll->carried_forward_to_next,
                        'manual_deductions' => $payroll->manual_deductions,
                        'loan_deduction' => $loanDeductionAmount,
                        'total' => $totalDeductions,
                    ],
                    'net_payable' => $netPayable,
                ],
                'stats' => [
                    'assigned_hours' => $assignedHours,
                    'worked_hours' => $workedHours,
                    'extra_hours' => $extraHours,
                    'late_early_minutes' => $lateEarlyMinutes,
                    'attendance_time_pattern' => $attendanceTimePattern,
                    'attendance_summary_pattern' => $attendanceSummaryPattern,
                    'extra_time_pattern' => $extraTimePattern,
                    'loan_installment' => $loanDeductionAmount,
                ],
                'allowance_details' => $allowanceDetails,
                'commission_details' => count($commissionDetails) === 0 ? $liveCommissionDetails : $commissionDetails,
                'deduction_details' => $deductionDetails,
                'attendance_breakdown' => $attendanceBreakdown,
                'loan_info' => $loanInfo,
                'payment_accounts' => [
                    'cash' => $cashAccounts->map(fn($a) => [
                        'id' => $a->id,
                        'title' => $a->title,
                        'account_code' => $a->account_code,
                        'balance' => (float)($a->calculated_balance ?? $a->current_balance),
                        'balance_formatted' => number_format($a->calculated_balance ?? $a->current_balance, 2),
                    ])->values(),
                    'bank' => $bankAccounts->map(fn($a) => [
                        'id' => $a->id,
                        'title' => $a->title,
                        'account_code' => $a->account_code,
                        'balance' => (float)($a->calculated_balance ?? $a->current_balance),
                        'balance_formatted' => number_format($a->calculated_balance ?? $a->current_balance, 2),
                    ])->values(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Internal Server Error: ' . $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ], 500);
        }
    }

    /**
     * Format payroll period based on payroll type
     */
    private function calculateShiftHours($shiftStart, $shiftEnd): float
    {
        $start = Carbon::parse(Carbon::parse($shiftStart)->format('H:i:s'));
        $end = Carbon::parse(Carbon::parse($shiftEnd)->format('H:i:s'));

        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return round($start->diffInMinutes($end, true) / 60, 2);
    }

    private function payrollLoanMonth(Payroll $payroll): string
    {
        return $payroll->payroll_type === 'daily'
            ? Carbon::parse($payroll->month)->format('Y-m')
            : substr($payroll->month, 0, 7);
    }

    private function formatPayrollPeriod($payroll): array
    {
        if ($payroll->payroll_type === 'daily') {
            // For daily: Display Date, Month, and Year (e.g., "15 March 2026")
            $date = \Carbon\Carbon::parse($payroll->month);

            return [
                'type' => 'daily',
                'formatted' => $date->format('d F Y'),
                'day' => $date->format('d'),
                'month' => $date->format('F'),
                'year' => $date->format('Y'),
            ];
        } else {
            // For monthly: Display Month and Year only (e.g., "March 2026")
            $date = \Carbon\Carbon::parse($payroll->month.'-01');

            return [
                'type' => 'monthly',
                'formatted' => $date->format('F Y'),
                'month' => $date->format('F'),
                'year' => $date->format('Y'),
            ];
        }
    }

    /**
     * Get attendance breakdown for payroll period
     */
    private function getAttendanceBreakdown($payroll): array
    {
        $employee = $payroll->employee;
        $structure = $this->payrollService->getEffectiveSalaryStructure($employee);
        
        if ($payroll->payroll_type === 'monthly') {
            if (!$structure) {
                return [
                    'has_data' => false,
                    'data_message' => 'Salary structure not found',
                    'total_deduction' => 0,
                    'absent_records' => [],
                    'late_records' => [],
                    'early_records' => []
                ];
            }

            $serviceData = $this->payrollService->calculateMonthlyAttendanceDeductions(
                $employee, 
                $payroll->month, 
                $structure
            );

            $breakdown = $serviceData['breakdown'];
            
            return [
                'has_data' => $breakdown['has_data'],
                'data_message' => $breakdown['has_data'] ? null : 'Attendance data incomplete for this period',
                'has_attendance_deductions' => $payroll->attendance_deductions > 0,
                'total_working_days' => $breakdown['total_working_days'],
                'days_present' => $breakdown['days_present'],
                'days_absent' => $breakdown['days_absent'],
                'late_check_ins' => $breakdown['late_check_ins'],
                'early_check_outs' => $breakdown['early_check_outs'],
                'late_minutes_total' => $breakdown['total_late_minutes'],
                'early_minutes_total' => $breakdown['total_early_minutes'],
                'total_deduction' => $payroll->attendance_deductions,
                'deduction_details' => [
                    'absence_deduction' => $breakdown['absence_deduction'],
                    'late_deduction' => $breakdown['late_deduction'],
                    'early_deduction' => $breakdown['early_deduction'],
                ],
                'absent_records' => $breakdown['absent_records'],
                'late_records' => $breakdown['late_records'] ?? [],
                'early_records' => $breakdown['early_records'] ?? [],
            ];
        } else {
            // For daily payroll
            $date = \Carbon\Carbon::parse($payroll->month);

            $attendance = Attendance::where('employee_id', $employee->id)
                ->where('date', $date->format('Y-m-d'))
                ->first();

            if ($attendance) {
                // Get specific deduction amounts from saved details
                $lateDeductionAmount = $payroll->details
                    ->filter(fn ($d) => str_contains(strtolower($d->name), 'late check-in'))
                    ->sum('amount');

                $earlyDeductionAmount = $payroll->details
                    ->filter(fn ($d) => str_contains(strtolower($d->name), 'early leave') || str_contains(strtolower($d->name), 'early check-out'))
                    ->sum('amount');

                return [
                    'has_data' => true,
                    'has_attendance_deductions' => $payroll->attendance_deductions > 0,
                    'date' => $date->format('Y-m-d'),
                    'formatted_date' => $date->format('d M Y'),
                    'day' => $date->format('l'),
                    'status' => $attendance->status,
                    'check_in' => $attendance->clock_in ? \Carbon\Carbon::parse($attendance->clock_in)->format('h:i A') : 'N/A',
                    'check_out' => $attendance->clock_out ? \Carbon\Carbon::parse($attendance->clock_out)->format('h:i A') : 'N/A',
                    'is_late' => $attendance->is_late,
                    'is_early_out' => $attendance->is_early_leave,
                    'late_minutes' => $attendance->late_minutes ?? 0,
                    'early_checkout_minutes' => $attendance->early_leave_minutes ?? 0,
                    'total_deduction' => $payroll->attendance_deductions,
                    'late_deduction_amount' => $lateDeductionAmount,
                    'early_deduction_amount' => $earlyDeductionAmount,
                ];
            }

            return [
                'has_data' => false,
                'data_message' => 'Attendance data incomplete for this period',
                'has_attendance_deductions' => false,
                'date' => $date->format('Y-m-d'),
                'status' => 'No attendance record',
            ];
        }
    }

    /**
     * Calculate working days in a date range (excluding weekends)
     */
    private function getWorkingDaysInRange($startDate, $endDate): int
    {
        $workingDays = 0;
        $current = $startDate->copy();

        while ($current->lte($endDate)) {
            // Exclude Saturdays (6) and Sundays (0)
            if (! in_array($current->dayOfWeek, [0, 6])) {
                $workingDays++;
            }
            $current->addDay();
        }

        return $workingDays;
    }

    /**
     * Generate payroll (manual or single employee)
     */
    public function generate(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'employee_id' => 'required|exists:hr_employees,id',
            'payroll_type' => 'required|in:monthly,daily',
            'month' => 'nullable|required_if:payroll_type,monthly',
            'date' => 'nullable|required_if:payroll_type,daily|date',
        ], [
            'month.required_if' => 'Please select a month for monthly payroll calculation.',
            'date.required_if' => 'Please select a specific date for daily wage calculation.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            DB::beginTransaction();

            $branchId = auth()->user()?->getBranchId();
            $employee = Employee::with('salaryStructure')
                ->when($branchId, fn ($q) => $q->branchScoped($branchId))
                ->findOrFail($request->employee_id);

            // Determine effective period and validation criteria
            $effectivePeriod = ($request->payroll_type === 'monthly') 
                ? trim($request->month) 
                : trim($request->date);

            // Re-check for existing payroll inside the transaction
            $existing = Payroll::where('employee_id', $employee->id)
                ->where('month', $effectivePeriod)
                ->where('payroll_type', $request->payroll_type)
                ->lockForUpdate()
                ->first();

            if ($existing && $existing->status === 'paid') {
                DB::rollBack();
                $typeLabel = ucfirst($request->payroll_type);
                return response()->json([
                    'error' => "🔒 <b>Paid Payroll Protected:</b> A paid {$typeLabel} payroll record (Ref ID: #{$existing->id}) already exists for <b>{$employee->full_name}</b> for the period <b>{$effectivePeriod}</b>. Paid payrolls cannot be overwritten.",
                ], 422);
            }

            $loanSnapshot = $existing && $request->payroll_type === 'monthly'
                ? $this->payrollService->getStoredPayrollLoanDeductionDetails($existing)
                : [];

            if ($request->payroll_type === 'monthly') {
                $payrollData = $this->payrollService->calculateMonthlyPayroll($employee, $request->month);
                $payrollData = $this->payrollService->preservePayrollLoanDeductionSnapshot($payrollData, $loanSnapshot);
                $payrollData['auto_generated'] = false; // Mark manual generation
            } else { // daily
                $attendance = Attendance::where('employee_id', $employee->id)
                    ->whereDate('date', $request->date)
                    ->first();

                $approvedLeave = \App\Models\Hr\Leave::getApprovedLeave($employee->id, $request->date);
                $isApprovedLeave = ($attendance && $attendance->status === 'leave') || ($approvedLeave !== null);

                if (! $attendance && $isApprovedLeave) {
                    $attendance = Attendance::create([
                        'employee_id' => $employee->id,
                        'date' => $request->date,
                        'status' => 'leave',
                    ]);
                }

                if (! $attendance || (! $attendance->clock_out && ! $isApprovedLeave)) {
                    DB::rollBack();
                    return response()->json([
                        'error' => "🕒 <b>Attendance Missing:</b> No completed attendance record (with clock-out) was found for <b>{$employee->full_name}</b> on {$request->date}.",
                    ], 422);
                }

                $payrollData = $this->payrollService->calculateDailyPayroll($employee, $attendance);
                $payrollData['auto_generated'] = false; // Mark manual generation
            }

            if ($existing) {
                // Remove old details before re-saving freshly calculated ones
                $existing->details()->delete();

                $existing->update(array_merge(
                    ['auto_generated' => false],
                    \Illuminate\Support\Arr::except($payrollData, ['allowance_details', 'deduction_details', 'new_pending_deductions', 'auto_generated'])
                ));
                $payroll = $existing;
            } else {
                $payroll = Payroll::create(array_merge(
                    ['employee_id' => $employee->id, 'auto_generated' => false],
                    \Illuminate\Support\Arr::except($payrollData, ['allowance_details', 'deduction_details', 'new_pending_deductions', 'auto_generated'])
                ));
            }

            // Save detailed breakdown
            $this->payrollService->savePayrollDetails(
                $payroll,
                $payrollData['allowance_details'] ?? [],
                $payrollData['deduction_details'] ?? [],
                $payrollData['commission_details'] ?? []
            );

            // Update pending deductions for daily payroll
            if ($request->payroll_type === 'daily') {
                $this->payrollService->updatePendingDeductions(
                    $employee,
                    $payrollData['new_pending_deductions'] ?? 0
                );
            }

            // Commit any pending commission updates for this employee
            $this->payrollService->commitCommissionUpdates($employee->id);

            DB::commit();

            return response()->json([
                'success' => "✨ <b>Success!</b> Payroll for <b>{$employee->full_name}</b> has been correctly generated and documented. ID: #{$payroll->id}.",
                'reload' => true,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'error' => '❌ <b>System Error:</b> ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Preview monthly payrolls for all salaried employees before generating
     */
    public function previewMonthly(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'month' => 'required|date_format:Y-m',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $branchId = auth()->user()?->getBranchId();
            $employees = Employee::forMonthlyPayroll()
                ->when($branchId, fn ($q) => $q->branchScoped($branchId))
                ->with(['activeSalaryStructure', 'designation', 'department'])
                ->get();

            if ($employees->isEmpty()) {
                return response()->json([
                    'error' => 'No eligible employees found for monthly payroll. Employees must be active and have either: (1) a salary structure without daily wages, OR (2) commission enabled.',
                ], 400);
            }
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Database error while fetching eligible employees: ' . $e->getMessage()
            ], 500);
        }

        $previews = [];
        
        /** @var Employee $employee */
        foreach ($employees as $employee) {
            $existsPaid = Payroll::where('employee_id', $employee->id)
                ->where('month', $request->month)
                ->where('payroll_type', 'monthly')
                ->where('status', 'paid')
                ->exists();

            if ($existsPaid) {
                continue;
            }

            try {
                $payrollData = $this->payrollService->calculateMonthlyPayroll($employee, $request->month);
                $existingPayroll = Payroll::where('employee_id', $employee->id)
                    ->where('month', $request->month)
                    ->where('payroll_type', 'monthly')
                    ->where('status', '!=', 'paid')
                    ->first();
                if ($existingPayroll) {
                    $loanSnapshot = $this->payrollService->getStoredPayrollLoanDeductionDetails($existingPayroll);
                    $payrollData = $this->payrollService->preservePayrollLoanDeductionSnapshot($payrollData, $loanSnapshot);
                }

                $previews[] = [
                    'employee_id' => $employee->id,
                    'employee_name' => $employee->full_name,
                    'designation' => $employee->designation->name ?? 'N/A',
                    'base_salary' => $payrollData['basic_salary'],
                    'allowances' => $payrollData['allowances'],
                    'commission' => $payrollData['commission'] ?? 0,
                    'fixed_deductions' => $payrollData['deductions'],
                    'attendance_deductions' => $payrollData['attendance_deductions'],
                    'days_absent' => $payrollData['attendance_breakdown']['days_absent'] ?? 0,
                    'net_salary' => $payrollData['net_salary']
                ];
            } catch (\Exception $e) {
                // Skip employees with calculation errors in preview
            }
        }

        return response()->json(['previews' => $previews]);
    }

    /**
     * Generate monthly payrolls for all salaried employees
     */
    public function generateMonthly(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'month' => 'required|date_format:Y-m',
            'custom_amounts' => 'nullable|array',
            'custom_amounts.*' => 'nullable|numeric|min:0'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            DB::beginTransaction();

            $branchId = auth()->user()?->getBranchId();

            // Get active employees eligible for monthly payroll using scope scoped by branch
            $employees = Employee::forMonthlyPayroll()
                ->when($branchId, fn ($q) => $q->branchScoped($branchId))
                ->with(['activeSalaryStructure', 'designation', 'department'])
                ->get();

            if ($employees->isEmpty()) {
                return response()->json([
                    'error' => 'No eligible employees found for monthly payroll. Employees must be active and have either: (1) a salary structure without daily wages, OR (2) commission enabled.',
                ], 400);
            }

            $generated = 0;
            $updated = 0;
            $skipped = 0;
            $errors = [];

            /** @var Employee $employee */
            foreach ($employees as $employee) {
                try {
                    $customAmount = $request->custom_amounts[$employee->id] ?? null;
                    
                    if (isset($request->custom_amounts) && !array_key_exists($employee->id, $request->custom_amounts)) {
                        continue; // If a preview was loaded and this employee wasn't in the list
                    }
                    
                    $existing = Payroll::where('employee_id', $employee->id)
                        ->where('month', trim($request->month))
                        ->where('payroll_type', 'monthly')
                        ->first();

                    if ($existing) {
                        if ($existing->status === 'paid') {
                            $skipped++;
                            continue;
                        }
                    }
                    $loanSnapshot = $existing
                        ? $this->payrollService->getStoredPayrollLoanDeductionDetails($existing)
                        : [];

                    $payrollData = $this->payrollService->calculateMonthlyPayroll($employee, $request->month);
                    $payrollData = $this->payrollService->preservePayrollLoanDeductionSnapshot($payrollData, $loanSnapshot);
                    
                    // Apply custom amount logic
                    if ($customAmount !== null && $customAmount !== '') {
                        $targetNet = floatval($customAmount);
                        $calculatedNet = $payrollData['net_salary'];
                        $loanDeduction = (float) collect($payrollData['deduction_details'] ?? [])
                            ->where('type', 'loan_deduction')
                            ->sum('amount');
                        $difference = $targetNet - $calculatedNet;
                        
                        if ($difference > 0) {
                            $payrollData['manual_allowances'] = $difference;
                            $payrollData['gross_salary'] += $difference;
                        } elseif ($difference < 0) {
                            // Ensure we don't deduct more than we can
                            $possibleDeduction = min(abs($difference), max(0,
                                $payrollData['gross_salary']
                                - $payrollData['deductions']
                                - $payrollData['attendance_deductions']
                                - $loanDeduction
                            ));
                            $payrollData['manual_deductions'] = $possibleDeduction;
                        }
                        
                        $payrollData['net_salary'] = $this->payrollService->calculateNetPayable(
                            (float) $payrollData['gross_salary'],
                            (float) $payrollData['deductions'],
                            (float) $payrollData['attendance_deductions'],
                            (float) $payrollData['manual_deductions'],
                            0,
                            $loanDeduction
                        );
                    }

                    if ($existing) {
                        // Remove old details before re-saving freshly calculated ones
                        $existing->details()->delete();

                        $existing->update(array_merge(
                            ['auto_generated' => true],
                            \Illuminate\Support\Arr::except($payrollData, ['allowance_details', 'deduction_details', 'breakdown', 'attendance_breakdown'])
                        ));
                        $payroll = $existing;
                        $updated++;
                    } else {
                        // Create Payroll Record
                        $payroll = Payroll::create(array_merge(
                            ['employee_id' => $employee->id],
                            \Illuminate\Support\Arr::except($payrollData, ['allowance_details', 'deduction_details', 'breakdown', 'attendance_breakdown'])
                        ));
                        $generated++;
                    }

                    // Save Details
                    $this->payrollService->savePayrollDetails(
                        $payroll,
                        $payrollData['allowance_details'] ?? [],
                        $payrollData['deduction_details'] ?? [],
                        $payrollData['commission_details'] ?? []
                    );

                    // Consolidate standalone commission payrolls into single monthly payroll card
                    $this->payrollService->consolidateEmployeeMonthPayrolls($employee->id, $request->month);

                    // Commit any commission updates for this employee
                    $this->payrollService->commitCommissionUpdates($employee->id);

                } catch (\Exception $e) {
                    $errors[] = $employee->full_name.': '.$e->getMessage();
                }
            }

            DB::commit();

            $msgParts = [];
            if ($generated > 0) $msgParts[] = "{$generated} new generated";
            if ($updated > 0) $msgParts[] = "{$updated} updated/re-calculated";
            $msg = implode(', ', $msgParts);
            if (empty($msg)) $msg = "No payrolls modified";

            return response()->json([
                'success' => "✅ Success! Monthly payroll processed: {$msg}. " . ($skipped > 0 ? "({$skipped} paid payrolls protected)" : ""),
                'errors' => $errors,
                'reload' => true,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'error' => '❌ Payroll Generation Failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate monthly payroll in background
     */
    public function generateMonthlyBackground(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'month' => 'required|date_format:Y-m',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // GenerateMonthlyPayrollJob::dispatch($request->month, auth()->id());

        return response()->json([
            'success' => 'Payroll generation started in background. You will be notified when completed.',
            'reload' => true,
        ]);
    }

    /**
     * Generate daily payrolls for all daily wage employees for a specific date
     */
    public function generateDaily(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'date' => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            DB::beginTransaction();

            $branchId = auth()->user()?->getBranchId();

            // Fetch active employees eligible for daily payroll using scope scoped by branch
            $employees = Employee::forDailyPayroll()
                ->when($branchId, fn ($q) => $q->branchScoped($branchId))
                ->with(['activeSalaryStructure', 'designation', 'department'])
                ->get();

            if ($employees->isEmpty()) {
                return response()->json([
                    'error' => 'No eligible employees found for daily payroll. Employees must be active, have daily wages enabled, and NOT have commission (commission employees are in monthly payroll).',
                ], 400);
            }

            $generated = 0;
            $updated = 0;
            $skipped = 0;
            $errors = [];

            /** @var Employee $employee */
            foreach ($employees as $employee) {
                // Check if payroll already exists for this attendance date
                $existing = Payroll::where('employee_id', $employee->id)
                    ->where('payroll_type', 'daily')
                    ->where('month', $request->date)
                    ->first();

                if ($existing) {
                    if ($existing->status === 'paid') {
                        $skipped++;
                        continue;
                    }
                    $existing->details()->where('type', '!=', 'commission')->delete();
                }

                // Get attendance for the date
                $attendance = Attendance::where('employee_id', $employee->id)
                    ->whereDate('date', $request->date)
                    ->first();

                $approvedLeave = \App\Models\Hr\Leave::getApprovedLeave($employee->id, $request->date);
                $isApprovedLeave = ($attendance && $attendance->status === 'leave') || ($approvedLeave !== null);

                if (! $attendance && $isApprovedLeave) {
                    $attendance = Attendance::create([
                        'employee_id' => $employee->id,
                        'date' => $request->date,
                        'status' => 'leave',
                    ]);
                }

                if (! $attendance || (! $attendance->clock_out && ! $isApprovedLeave)) {
                    $errors[] = $employee->full_name.': No completed attendance found.';

                    continue;
                }

                try {
                    $payrollData = $this->payrollService->calculateDailyPayroll($employee, $attendance);

                    if ($existing) {
                        $existing->update(array_merge(
                            ['auto_generated' => true],
                            Arr::except($payrollData, ['allowance_details', 'deduction_details', 'new_pending_deductions'])
                        ));
                        $payroll = $existing;
                        $updated++;
                    } else {
                        $payroll = Payroll::create(array_merge(
                            ['employee_id' => $employee->id],
                            Arr::except($payrollData, ['allowance_details', 'deduction_details', 'new_pending_deductions'])
                        ));
                        $generated++;
                    }

                    $this->payrollService->savePayrollDetails(
                        $payroll,
                        $payrollData['allowance_details'] ?? [],
                        $payrollData['deduction_details'] ?? []
                    );

                    $this->payrollService->updatePendingDeductions(
                        $employee,
                        $payrollData['new_pending_deductions'] ?? 0
                    );

                } catch (\Exception $e) {
                    $errors[] = $employee->full_name.': '.$e->getMessage();
                }
            }

            DB::commit();

            $msgParts = [];
            if ($generated > 0) $msgParts[] = "{$generated} new generated";
            if ($updated > 0) $msgParts[] = "{$updated} updated/re-calculated";
            $msg = implode(', ', $msgParts);
            if (empty($msg)) $msg = "No daily payrolls modified";

            return response()->json([
                'success' => "✅ Daily payroll processed: {$msg}. " . ($skipped > 0 ? "({$skipped} paid payrolls protected)" : ""),
                'errors' => $errors,
                'reload' => true,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'error' => '❌ Processing Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate daily payroll in background
     */
    public function generateDailyBackground(Request $request)
    {
        if (! auth()->user()->can('hr.payroll.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'date' => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // GenerateDailyPayrollJob::dispatch($request->date, auth()->id());

        return response()->json([
            'success' => 'Daily payroll generation started in background. You will be notified when completed.',
            'reload' => true,
        ]);
    }

    /**
     * Update payroll (add manual allowances/deductions, edit notes)
     */
    public function update(Request $request, $id)
    {
        if (! auth()->user()->can('hr.payroll.edit')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $payroll = $id instanceof Payroll ? $id : Payroll::findOrFail($id);

        if (! $payroll->canEdit()) {
            return response()->json([
                'error' => 'Cannot edit paid payroll.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'manual_allowances' => 'nullable|numeric|min:0',
            'manual_deductions' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            DB::beginTransaction();

            // Update manual adjustments
            $payroll->update([
                'manual_allowances' => $request->manual_allowances ?? 0,
                'manual_deductions' => $request->manual_deductions ?? 0,
                'notes' => $request->notes,
            ]);

            // Recalculate net salary
            $grossSalary = (float) $payroll->basic_salary +
                (float) $payroll->allowances +
                (float) $payroll->manual_allowances +
                (float) $payroll->commission;
            $loanDeduction = $this->payrollService->getPayrollLoanDeductionAmount($payroll);
            $fixedDeductions = (float) $payroll->deductions;
            if ($payroll->payroll_type === 'daily') {
                $fixedDeductions = max(0, $fixedDeductions - $loanDeduction);
            }

            $payroll->update([
                'gross_salary' => $grossSalary,
                'net_salary' => $this->payrollService->calculateNetPayable(
                    $grossSalary,
                    $fixedDeductions,
                    (float) $payroll->attendance_deductions,
                    (float) $payroll->manual_deductions,
                    (float) $payroll->carried_forward_deduction,
                    $loanDeduction
                ),
            ]);

            DB::commit();

            return response()->json([
                'success' => 'Payroll updated successfully.',
                'payroll' => $payroll->fresh(),
                'reload' => true,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'errors' => ['general' => [$e->getMessage()]],
            ], 422);
        }
    }

    /**
     * Mark payroll as reviewed
     */
    public function markReviewed($id)
    {
        if (! auth()->user()->can('hr.payroll.edit')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $payroll = $id instanceof Payroll ? $id : Payroll::findOrFail($id);

        if (! $payroll->canMarkReviewed()) {
            return response()->json([
                'error' => 'Payroll is not in generated status.',
            ], 403);
        }

        $payroll->update([
            'status' => 'reviewed',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return response()->json([
            'success' => 'Payroll marked as reviewed successfully.',
            'reload' => true,
        ]);
    }

    /**
     * Process payroll payment (Apply adjustments AND mark as paid)
     */
    /**
     * Process payroll payment (Apply adjustments AND mark as paid via Cash or Bank)
     */
    public function processPayment(Request $request, $id)
    {
        if (! auth()->user()->can('hr.payroll.edit')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $payroll = $id instanceof Payroll ? $id : Payroll::findOrFail($id);

        if (! $payroll->canMarkPaid()) {
            return response()->json(['error' => 'Payroll cannot be marked as paid.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'payment_method'    => 'required|in:cash,bank',
            'cash_account_id'   => 'required_if:payment_method,cash|nullable|exists:accounts,id',
            'bank_account_id'   => 'required_if:payment_method,bank|nullable|exists:accounts,id',
            'payment_date'      => 'nullable|date',
            'cheque_no'         => 'nullable|string|max:100',
            'cheque_date'       => 'nullable|date',
            'manual_allowances' => 'nullable|numeric|min:0',
            'manual_deductions' => 'nullable|numeric|min:0',
            'notes'             => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            DB::beginTransaction();

            $payroll = Payroll::whereKey($payroll->id)->lockForUpdate()->firstOrFail();
            if (! $payroll->canMarkPaid()) {
                DB::rollBack();

                return response()->json(['error' => 'Payroll cannot be marked as paid.'], 403);
            }

            $manualAllowances = $request->manual_allowances ?? 0;
            $manualDeductions = $request->manual_deductions ?? 0;

            $existingLoanPayments = \App\Models\Hr\LoanPayment::where('payroll_id', $payroll->id)->get();
            $loanDeductionLines = $this->payrollService->getPayrollLoanDeductionDetails($payroll);
            $loanAmountsById = collect($loanDeductionLines)
                ->filter(fn ($line) => ! empty($line['loan_id']))
                ->groupBy('loan_id')
                ->map(fn ($lines) => (float) collect($lines)->sum('amount'));
            $loanDeductionAmount = (float) collect($loanDeductionLines)->sum('amount');

            $previousMonthlyPayrolls = collect();
            if ($payroll->payroll_type === 'monthly') {
                $previousMonthlyPayrolls = Payroll::where('employee_id', $payroll->employee_id)
                    ->where('payroll_type', 'monthly')
                    ->where('month', '<', $payroll->month)
                    ->where('status', '!=', 'paid')
                    ->lockForUpdate()
                    ->get(['id', 'status', 'net_salary', 'paid_amount', 'payment_date', 'payment_notes']);
            }

            $loanIds = $existingLoanPayments->pluck('loan_id')
                ->merge($loanAmountsById->keys())
                ->filter()
                ->unique()
                ->values();
            $loanSnapshots = Loan::whereIn('id', $loanIds)
                ->lockForUpdate()
                ->get(['id', 'status', 'paid_amount', 'installments_paid']);
            $scheduledDeductionSnapshots = \App\Models\Hr\LoanScheduledDeduction::whereIn('loan_id', $loanIds)
                ->where('deduction_month', $this->payrollLoanMonth($payroll))
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get(['id', 'status']);

            $payroll->payment_revert_snapshot = [
                'payroll' => Arr::only($payroll->getAttributes(), [
                    'status',
                    'manual_allowances',
                    'manual_deductions',
                    'gross_salary',
                    'net_salary',
                    'paid_amount',
                    'payment_method',
                    'salary_account_id',
                    'voucher_id',
                    'payment_date',
                    'payment_notes',
                ]),
                'consolidated_payrolls' => $previousMonthlyPayrolls->map(fn ($previousPayroll) => [
                    'id' => $previousPayroll->id,
                    'attributes' => Arr::only($previousPayroll->getAttributes(), [
                        'status',
                        'paid_amount',
                        'payment_date',
                        'payment_notes',
                    ]),
                ])->all(),
                'loans' => $loanSnapshots->map(fn ($loan) => Arr::only($loan->getAttributes(), [
                    'id',
                    'status',
                    'paid_amount',
                    'installments_paid',
                ]))->all(),
                'scheduled_deductions' => $scheduledDeductionSnapshots->map(fn ($deduction) => [
                    'id' => $deduction->id,
                    'status' => $deduction->status,
                ])->all(),
                'loan_payments' => $existingLoanPayments->map(fn ($payment) => Arr::only($payment->getAttributes(), [
                    'id',
                    'amount',
                    'payment_date',
                    'type',
                    'source',
                    'payroll_id',
                    'reference',
                    'notes',
                ]))->all(),
            ];
            $payroll->save();

            $loanNote = $loanDeductionAmount > 0
                ? '<br>Loan deduction: <b>Rs. '.number_format($loanDeductionAmount, 2).'</b>'
                : '';
            $fixedDeductions = (float) $payroll->deductions;
            if ($payroll->payroll_type === 'daily') {
                $fixedDeductions = max(0, $fixedDeductions - $loanDeductionAmount);
            }

            $grossSalary = $payroll->basic_salary
                + $payroll->allowances
                + $manualAllowances
                + $payroll->commission;

            $netSalary = $this->payrollService->calculateNetPayable(
                (float) $grossSalary,
                $fixedDeductions,
                (float) $payroll->attendance_deductions,
                (float) $manualDeductions,
                (float) $payroll->carried_forward_deduction,
                $loanDeductionAmount
            );

            // Determine payment method and paying account
            $paymentMethod = $request->payment_method;
            $payingAccountId = ($paymentMethod === 'cash') ? $request->cash_account_id : $request->bank_account_id;
            $payingAccount = Account::findOrFail($payingAccountId);

            // ── Create Cash / Bank Payment Voucher via Unified VoucherService ──
            $branchId = $payroll->employee->branch_id ?? auth()->user()?->getBranchId() ?? 1;
            $branch = Branch::find($branchId);
            $locationName = $branch ? $branch->name : 'HEAD OFFICE';

            $period = (strlen($payroll->month) === 7 && str_contains($payroll->month, '-')) 
                ? Carbon::parse($payroll->month . '-01')->format('M Y') 
                : $payroll->month;

            $narration = "Salary Payment - {$payroll->employee->full_name} ({$period})";
            if ($request->filled('notes')) {
                $narration .= " - " . $request->notes;
            }

            $expenseHead = AccountHead::where('name', 'like', '%Expense%')->first();
            $salaryExpenseAccount = Account::where('status', 1)
                ->where(function($q) {
                    $q->where('title', 'like', '%SALARY%')
                      ->orWhere('title', 'like', '%WAGES%');
                })
                ->first();

            if (! $salaryExpenseAccount) {
                $salaryExpenseAccount = Account::create([
                    'head_id'         => $expenseHead?->id ?? 7,
                    'title'           => 'SALARIES & WAGES EXPENSE',
                    'account_code'    => 'HEAD-006-SALARY',
                    'opening_balance' => 0.00,
                    'current_balance' => 0.00,
                    'type'            => 'Debit',
                    'status'          => 1,
                    'is_active'       => 1,
                    'branch_id'       => $branchId,
                ]);
            }

            $voucherType = ($paymentMethod === 'bank') ? 'bpv' : 'cpv';
            $paymentDate = $request->payment_date ? Carbon::parse($request->payment_date)->toDateString() : now()->toDateString();

            $headerData = [
                'voucher_type' => $voucherType,
                'date'         => $paymentDate,
                'location'     => $locationName,
                'cheque_no'    => ($paymentMethod === 'bank') ? $request->cheque_no : null,
                'cheque_date'  => ($paymentMethod === 'bank') ? $request->cheque_date : null,
                'remarks'      => $narration,
                'branch_id'    => $branchId,
                'status'       => 'posted',
            ];

            $lines = [
                [
                    'account_id' => $salaryExpenseAccount->id,
                    'debit'      => $netSalary,
                    'credit'     => 0,
                    'narration'  => $narration,
                ],
                [
                    'account_id' => $payingAccount->id,
                    'debit'      => 0,
                    'credit'     => $netSalary,
                    'narration'  => $narration,
                ],
            ];

            $voucherService = app(VoucherService::class);
            $voucher = $voucherService->createVoucher($headerData, $lines, auth()->id());

            // Mark as paid
            $payroll->update([
                'status'            => 'paid',
                'manual_allowances' => $manualAllowances,
                'manual_deductions' => $manualDeductions,
                'gross_salary'      => $grossSalary,
                'net_salary'        => $netSalary,
                'paid_amount'       => $netSalary,
                'payment_method'    => $paymentMethod,
                'salary_account_id' => $payingAccount->id,
                'voucher_id'        => $voucher->id,
                'payment_date'      => $paymentDate,
                'payment_notes'     => $request->notes,
            ]);

            // Post loan balances only when the payroll itself is disbursed.
            foreach ($existingLoanPayments->groupBy('loan_id') as $loanId => $payments) {
                $loan = Loan::whereKey($loanId)->lockForUpdate()->first();
                $targetAmount = $loanAmountsById->get($loanId);

                if ($loan && $targetAmount !== null && $payments->count() === 1
                    && $payments->first()->source === 'payroll_auto') {
                    $payment = $payments->first();
                    $loan->paid_amount = max(
                        0,
                        (float) $loan->paid_amount + (float) $targetAmount - (float) $payment->amount
                    );
                    $payment->amount = $targetAmount;
                    $payment->payment_date = $paymentDate;
                    $payment->save();
                    $loanAmountsById->forget($loanId);
                } else {
                    foreach ($payments as $payment) {
                        $payment->payment_date = $paymentDate;
                        $payment->save();
                    }
                    $loanAmountsById->forget($loanId);
                }

                if ($loan) {
                    $loan->status = Loan::statusForBalance((float) $loan->paid_amount, (float) $loan->amount);
                    $loan->save();
                    \App\Models\Hr\LoanScheduledDeduction::where('loan_id', $loan->id)
                        ->where('deduction_month', $this->payrollLoanMonth($payroll))
                        ->where('status', 'pending')
                        ->update(['status' => 'deducted']);
                }
            }

            foreach ($loanAmountsById as $loanId => $amount) {
                if ($amount <= 0) {
                    continue;
                }

                $loan = Loan::whereKey($loanId)->lockForUpdate()->first();
                if (! $loan) {
                    continue;
                }

                \App\Models\Hr\LoanPayment::create([
                    'loan_id'      => $loan->id,
                    'amount'       => $amount,
                    'payment_date' => $paymentDate,
                    'type'         => 'salary_deduction',
                    'source'       => 'payroll_auto',
                    'payroll_id'   => $payroll->id,
                    'reference'    => 'PAYROLL-'.$payroll->id,
                    'notes'        => "Auto-deducted from {$payroll->month} payroll",
                ]);

                $loan->paid_amount = min((float) $loan->amount, (float) $loan->paid_amount + (float) $amount);
                $loan->installments_paid = (int) $loan->installments_paid + 1;
                $loan->status = Loan::statusForBalance((float) $loan->paid_amount, (float) $loan->amount);
                $loan->save();

                \App\Models\Hr\LoanScheduledDeduction::where('loan_id', $loan->id)
                    ->where('deduction_month', $this->payrollLoanMonth($payroll))
                    ->where('status', 'pending')
                    ->update(['status' => 'deducted']);
            }

            // ── Finalize Sales Commission Tracking ──
            $commissionDetails = $payroll->details()->where('type', 'commission')->get();
            foreach ($commissionDetails as $cd) {
                if (preg_match('/(?:Sale\s*#|Invoice\s*#|#)([A-Za-z0-9\-]+)/i', $cd->name . ' ' . $cd->description, $matches)) {
                    $invNo = trim($matches[1]);
                    Sale::where('invoice_no', $invNo)
                        ->increment('commission_paid', floatval($cd->amount));
                }
            }

            // ── Clear / Mark as Paid any previous unpaid monthly payrolls consolidated into this payout ──
            foreach ($previousMonthlyPayrolls as $previousPayroll) {
                $previousPayroll->update([
                    'status'        => 'paid',
                    'paid_amount'   => $previousPayroll->net_salary,
                    'payment_date'  => $paymentDate,
                    'payment_notes' => "Consolidated & paid via {$payroll->month} Payroll (#{$payroll->id})",
                ]);
            }

            DB::commit();

            $payingAccount->refresh();
            $newBalance = (float)($payingAccount->calculated_balance ?? $payingAccount->current_balance);
            $voucherNo = $voucher ? $voucher->voucher_no : 'N/A';
            $voucherId = $voucher ? $voucher->id : null;
            $modeLabel = ($paymentMethod === 'bank') ? "Bank ({$payingAccount->title})" : "Cash in Hand ({$payingAccount->title})";

            return response()->json([
                'success' => "💸 <b>Salary Disbursed Successfully!</b><br>" .
                             "Amount: <b>Rs. " . number_format($netSalary, 2) . "</b><br>" .
                             "Disbursed From: <b>{$modeLabel}</b><br>" .
                             "Account Balance: <b>Rs. " . number_format($newBalance, 2) . "</b><br>" .
                             ($voucher ? "Payment Voucher: <b><a href='/vouchers/{$voucherId}' target='_blank' style='color:#2563eb; text-decoration:underline;'>{$voucherNo}</a></b> posted to ledger." : "") .
                             $loanNote,
                'voucher_no'     => $voucherNo,
                'voucher_id'     => $voucherId,
                'paying_account' => $payingAccount->title,
                'new_balance'    => $newBalance,
                'net_salary'     => $netSalary,
                'reload'         => true,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => '❌ System Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Revert paid payroll back to generated (unpaid) state, reversing voucher and deductions
     */
    public function revertPayment($id)
    {
        if (! auth()->user()->can('hr.payroll.edit')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $payrollId = $id instanceof Payroll ? $id->id : $id;

        try {
            DB::beginTransaction();

            $payroll = Payroll::whereKey($payrollId)->lockForUpdate()->firstOrFail();
            if ($payroll->status !== 'paid') {
                DB::rollBack();

                return response()->json(['error' => 'Payroll is not marked as paid.'], 400);
            }

            $snapshot = $payroll->payment_revert_snapshot;
            $hasSnapshot = is_array($snapshot) && isset($snapshot['payroll']);

            // 1. Delete and reverse Voucher if created
            if ($payroll->voucher_id) {
                $voucher = VoucherMaster::find($payroll->voucher_id);
                if ($voucher) {
                    $voucherService = app(VoucherService::class);
                    $voucherService->deleteVoucher($voucher);
                }
            }

            // 2. Reverse Loan Payments associated with this payroll
            $loanPayments = \App\Models\Hr\LoanPayment::where('payroll_id', $payroll->id)->get();
            if ($hasSnapshot) {
                $originalLoanPayments = collect($snapshot['loan_payments'] ?? [])->keyBy('id');
                foreach ($loanPayments as $loanPayment) {
                    $originalPayment = $originalLoanPayments->get($loanPayment->id);
                    if ($originalPayment) {
                        $loanPayment->update(Arr::only($originalPayment, [
                            'amount',
                            'payment_date',
                            'type',
                            'source',
                            'payroll_id',
                            'reference',
                            'notes',
                        ]));
                    } else {
                        $loanPayment->delete();
                    }
                }

                foreach ($snapshot['loans'] ?? [] as $loanSnapshot) {
                    Loan::whereKey($loanSnapshot['id'])->update(Arr::only($loanSnapshot, [
                        'status',
                        'paid_amount',
                        'installments_paid',
                    ]));
                }

                foreach ($snapshot['scheduled_deductions'] ?? [] as $deductionSnapshot) {
                    \App\Models\Hr\LoanScheduledDeduction::whereKey($deductionSnapshot['id'])
                        ->update(['status' => $deductionSnapshot['status']]);
                }

                foreach ($snapshot['consolidated_payrolls'] ?? [] as $previousPayrollSnapshot) {
                    Payroll::whereKey($previousPayrollSnapshot['id'])
                        ->update(Arr::only($previousPayrollSnapshot['attributes'], [
                            'status',
                            'paid_amount',
                            'payment_date',
                            'payment_notes',
                        ]));
                }
            } else {
                foreach ($loanPayments as $loanPayment) {
                    $loan = $loanPayment->loan;
                    if ($loan) {
                        $loan->decrement('paid_amount', $loanPayment->amount);
                        $loan->decrement('installments_paid');
                        $loan->refresh();
                        if ($loan->status === 'paid' && $loan->paid_amount < $loan->amount) {
                            $loan->update(['status' => 'approved']);
                        }
                    }
                    \App\Models\Hr\LoanScheduledDeduction::where('loan_id', $loanPayment->loan_id)
                        ->where('deduction_month', $this->payrollLoanMonth($payroll))
                        ->where('status', 'deducted')
                        ->update(['status' => 'pending']);
                    $loanPayment->delete();
                }
            }

            // 3. Reverse Sales Commission tracking
            $commissionDetails = $payroll->details()->where('type', 'commission')->get();
            foreach ($commissionDetails as $cd) {
                if (preg_match('/(?:Sale\s*#|Invoice\s*#|#)([A-Za-z0-9\-]+)/i', $cd->name . ' ' . $cd->description, $matches)) {
                    $invNo = trim($matches[1]);
                    Sale::where('invoice_no', $invNo)
                        ->decrement('commission_paid', floatval($cd->amount));
                }
            }

            // 4. Restore the exact pre-payment payroll fields when a snapshot exists.
            if ($hasSnapshot) {
                $payroll->update($snapshot['payroll']);
            } else {
                $payroll->update([
                    'status'            => 'generated',
                    'paid_amount'       => 0,
                    'payment_date'      => null,
                    'payment_method'    => null,
                    'voucher_id'        => null,
                    'salary_account_id' => null,
                    'payment_notes'     => null,
                ]);
            }
            $payroll->payment_revert_snapshot = null;
            $payroll->save();

            DB::commit();

            return response()->json([
                'success' => "Payment reverted successfully for <b>{$payroll->employee->full_name}</b>. Status is now unpaid/generated.",
                'reload'  => true,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to revert payment: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Delete payroll (allows deleting even if paid by safely reversing voucher & deductions)
     */
    public function destroy($id)
    {
        if (! auth()->user()->can('hr.payroll.delete')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $payroll = $id instanceof Payroll ? $id : Payroll::findOrFail($id);

        try {
            DB::beginTransaction();

            // If paid, cleanly reverse voucher, loan payments, and commission first
            if ($payroll->status === 'paid') {
                if ($payroll->voucher_id) {
                    $voucher = VoucherMaster::find($payroll->voucher_id);
                    if ($voucher) {
                        $voucherService = app(VoucherService::class);
                        $voucherService->deleteVoucher($voucher);
                    }
                }

                $loanPayments = \App\Models\Hr\LoanPayment::where('payroll_id', $payroll->id)->get();
                foreach ($loanPayments as $lp) {
                    $loan = $lp->loan;
                    if ($loan) {
                        $loan->decrement('paid_amount', $lp->amount);
                        $loan->decrement('installments_paid');
                        if ($loan->status === 'paid' && $loan->paid_amount < $loan->amount) {
                            $loan->update(['status' => 'approved']);
                        }
                    }
                    \App\Models\Hr\LoanScheduledDeduction::where('loan_id', $lp->loan_id)
                        ->where('deduction_month', $this->payrollLoanMonth($payroll))
                        ->where('status', 'deducted')
                        ->update(['status' => 'pending']);
                    $lp->delete();
                }

                $commissionDetails = $payroll->details()->where('type', 'commission')->get();
                foreach ($commissionDetails as $cd) {
                    if (preg_match('/(?:Sale\s*#|Invoice\s*#|#)([A-Za-z0-9\-]+)/i', $cd->name . ' ' . $cd->description, $matches)) {
                        $invNo = trim($matches[1]);
                        Sale::where('invoice_no', $invNo)
                            ->decrement('commission_paid', floatval($cd->amount));
                    }
                }
            }

            // Delete breakdown details
            $payroll->details()->delete();

            // Delete payroll record
            $payroll->delete();

            DB::commit();

            return response()->json([
                'success' => 'Payroll deleted successfully.',
                'reload'  => true,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to delete payroll: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Auto-generate daily payroll when employee checks out
     * This should be called from attendance checkout process
     */
    public function autoGenerateDaily(Employee $employee, Attendance $attendance)
    {
        // Check if employee uses daily wages
        $structure = $employee->activeSalaryStructure ?? $employee->salaryStructure;
        if (! $structure || ! $structure->use_daily_wages) {
            return;
        }

        // Check if payroll already exists for this exact date
        $date = $attendance->date;
        $exists = Payroll::where('employee_id', $employee->id)
            ->where('month', $date)
            ->where('payroll_type', 'daily')
            ->exists();

        if ($exists) {
            return;
        }

        try {
            DB::beginTransaction();

            $payrollData = $this->payrollService->calculateDailyPayroll($employee, $attendance);

            $payroll = Payroll::create(array_merge(
                ['employee_id' => $employee->id],
                Arr::except($payrollData, ['allowance_details', 'deduction_details', 'new_pending_deductions'])
            ));

            $this->payrollService->savePayrollDetails(
                $payroll,
                $payrollData['allowance_details'] ?? [],
                $payrollData['deduction_details'] ?? []
            );

            $this->payrollService->updatePendingDeductions(
                $employee,
                $payrollData['new_pending_deductions'] ?? 0
            );

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Auto-generate daily payroll failed: '.$e->getMessage());
        }
    }

    /**
     * Display Employee Self-Service Commission Portal
     */
    public function myCommission(Request $request)
    {
        $user = auth()->user();
        $branchId = $user?->getBranchId();
        
        // Find employee associated with logged in user or selected filter
        $employee = null;
        if ($request->filled('employee_id') && ($user->isSuperAdmin() || $user->can('hr.payroll.view'))) {
            $employee = Employee::when($branchId, fn($q) => $q->where('branch_id', $branchId))
                ->find($request->employee_id);
        }

        if (!$employee) {
            $employee = Employee::where(function($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhere('email', $user->email);
                })
                ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
                ->first();
        }

        if (!$employee && ($user->isSuperAdmin() || $user->can('hr.payroll.view'))) {
            $employee = Employee::active()
                ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
                ->first();
        }

        if (!$employee) {
            return view('hr.payroll.my-commission', [
                'employee' => null,
                'sales' => collect(),
                'summary' => [
                    'total_sales_count' => 0,
                    'total_sales_net' => 0,
                    'total_commission_earned' => 0,
                    'total_commission_paid' => 0,
                    'total_commission_pending' => 0,
                ],
                'employees' => Employee::active()
                    ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
                    ->orderBy('first_name')
                    ->get(),
            ]);
        }

        // Fetch all sales for this employee (strictly scoped to active branch if set)
        $salesRaw = \App\Models\Sale::with(['customer_relation', 'payments'])
            ->where('employee_id', $employee->id)
            ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
            ->latest()
            ->get();

        $processedSales = [];
        $totalNetSum = 0;
        $totalCommissionEarned = 0;
        $totalCommissionPaid = 0;
        $totalCommissionPending = 0;

        foreach ($salesRaw as $sale) {
            $saleTotal = floatval($sale->total_net);
            $gst       = floatval($sale->total_gst ?? 0);
            $advTax    = floatval($sale->total_adv_tax ?? 0);
            
            // Tax-exclusive base: Net Amount minus GST (18%) and Sale Tax (5%)
            $taxExclusiveBase = max(0, $saleTotal - $gst - $advTax);
            
            $commPct = $sale->commission_percentage !== null ? floatval($sale->commission_percentage) : 1.0;
            $maxComm = round($taxExclusiveBase * ($commPct / 100), 2);

            $posPaid = max(0, floatval($sale->cash) + floatval($sale->card) - max(0, floatval($sale->change)));
            $customerPaymentsSum = $sale->payments->sum('amount');
            $totalReceived = $posPaid + $customerPaymentsSum;
            
            $isFullyPaid = ($totalReceived >= ($saleTotal - 0.01)) && ($saleTotal > 0);
            $commPaid = floatval($sale->commission_paid);

            // Status determination
            if ($commPaid >= $maxComm && $maxComm > 0) {
                $status = 'PAID';
                $statusLabel = 'Salary Mein Add Ho Gaya';
                $statusBadge = 'bg-success';
            } elseif ($isFullyPaid && $maxComm > 0) {
                $status = 'READY';
                $statusLabel = 'Payment Recv - Agli Salary Mein Add Hoga';
                $statusBadge = 'bg-primary';
            } elseif ($sale->sale_status !== 'post') {
                $status = 'DC_ONLY';
                $statusLabel = 'DC Note (Invoice Pending)';
                $statusBadge = 'bg-secondary';
            } else {
                $status = 'AWAITING_PAYMENT';
                $statusLabel = 'Customer Payment Pending';
                $statusBadge = 'bg-warning text-dark';
            }

            $commPending = max(0, $maxComm - $commPaid);

            $totalNetSum += $saleTotal;
            $totalCommissionEarned += $maxComm;
            $totalCommissionPaid += $commPaid;
            $totalCommissionPending += $commPending;

            $processedSales[] = [
                'sale' => $sale,
                'invoice_no' => $sale->invoice_no,
                'date' => $sale->sale_date ?? $sale->created_at->format('Y-m-d'),
                'customer' => $sale->customer_relation->customer_name ?? 'N/A',
                'total_net' => $saleTotal,
                'total_gst' => $gst,
                'total_adv_tax' => $advTax,
                'tax_base' => $taxExclusiveBase,
                'comm_pct' => $commPct,
                'max_comm' => $maxComm,
                'received' => $totalReceived,
                'is_fully_paid' => $isFullyPaid,
                'comm_paid' => $commPaid,
                'comm_pending' => $commPending,
                'status' => $status,
                'status_label' => $statusLabel,
                'status_badge' => $statusBadge,
            ];
        }

        $allEmployees = (auth()->user()->isSuperAdmin() || auth()->user()->can('hr.payroll.view'))
            ? Employee::active()
                ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
                ->orderBy('first_name')
                ->get()
            : collect();

        return view('hr.payroll.my-commission', [
            'employee' => $employee,
            'sales' => collect($processedSales),
            'summary' => [
                'total_sales_count' => count($processedSales),
                'total_sales_net' => $totalNetSum,
                'total_commission_earned' => $totalCommissionEarned,
                'total_commission_paid' => $totalCommissionPaid,
                'total_commission_pending' => $totalCommissionPending,
            ],
            'employees' => $allEmployees,
        ]);
    }
}
