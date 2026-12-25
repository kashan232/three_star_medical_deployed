<?php

namespace App\Http\Controllers;

use App\Http\Traits\BranchScoped;
use App\Models\Account;
use App\Models\RentReceipt;
use App\Services\BalanceService;
use App\Services\JournalEntryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RentReceiptController extends Controller
{
    use BranchScoped;

    public function index(Request $request)
    {
        $branchId = $this->getBranchId();
        $selectedMonth = $request->filled('rent_month') ? trim($request->rent_month) : now()->format('Y-m');
        $filterMonth = $request->filled('rent_month') ? trim($request->rent_month) : null;
        $search = $request->filled('search') ? trim($request->search) : null;

        $query = RentReceipt::with(['account', 'incomeAccount', 'branch', 'createdBy'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($filterMonth, fn ($q) => $q->where('rent_month', $filterMonth))
            ->when($search, function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('receipt_no', 'like', "%{$search}%")
                        ->orWhere('shop_name', 'like', "%{$search}%")
                        ->orWhere('remarks', 'like', "%{$search}%")
                        ->orWhereHas('account', fn ($aq) => $aq->where('title', 'like', "%{$search}%"));
                });
            })
            ->orderByDesc('receipt_date')
            ->orderByDesc('id');

        $rentReceipts = $query->get();

        $baseScope = RentReceipt::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        $monthTotal = (float) (clone $baseScope)
            ->where('rent_month', $selectedMonth)
            ->sum('amount');

        $overallTotal = (float) (clone $baseScope)->sum('amount');
        $totalEntries = (int) (clone $baseScope)->count();

        $accounts = $branchId
            ? app(BalanceService::class)->getPaymentAccounts($branchId)
            : collect();

        try {
            $selectedMonthLabel = Carbon::createFromFormat('Y-m', $selectedMonth)->format('M Y');
        } catch (\Throwable $e) {
            $selectedMonthLabel = $selectedMonth;
        }

        return view('admin_panel.rent_receipts.index', compact(
            'rentReceipts',
            'accounts',
            'monthTotal',
            'overallTotal',
            'totalEntries',
            'selectedMonth',
            'selectedMonthLabel',
            'filterMonth',
            'search',
            'branchId'
        ));
    }

    public function store(Request $request)
    {
        $branchId = $this->getBranchId();
        if (! $branchId) {
            return redirect()
                ->route('rent.receipts.index')
                ->with('error', 'Please select a specific branch from the top switcher before receiving rent. Operations cannot be performed under "All Branches".')
                ->withInput();
        }

        $validated = $request->validate([
            'shop_name'    => 'required|string|max:255',
            'rent_month'   => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'receipt_date' => 'required|date',
            'amount'       => 'required|numeric|gt:0',
            'account_id'   => 'required|exists:accounts,id',
            'remarks'      => 'nullable|string|max:1000',
        ]);

        $account = Account::findOrFail($validated['account_id']);
        if ((int) $account->branch_id !== (int) $branchId) {
            return redirect()
                ->route('rent.receipts.index')
                ->with('error', 'Selected account does not belong to the active branch.')
                ->withInput();
        }

        DB::transaction(function () use ($validated, $branchId) {
            $balanceService = app(BalanceService::class);
            $journalService = app(JournalEntryService::class);

            $incomeAccountId = $balanceService->getRentalIncomeAccountId($branchId);
            $receiptNo = RentReceipt::generateReceiptNo($branchId);
            $amount = (float) $validated['amount'];
            $date = Carbon::parse($validated['receipt_date'])->format('Y-m-d');

            $rentReceipt = RentReceipt::create([
                'branch_id'         => $branchId,
                'receipt_no'        => $receiptNo,
                'shop_name'         => trim($validated['shop_name']),
                'rent_month'        => $validated['rent_month'],
                'receipt_date'      => $date,
                'amount'            => $amount,
                'account_id'        => (int) $validated['account_id'],
                'income_account_id' => $incomeAccountId,
                'status'            => 'received',
                'remarks'           => $validated['remarks'] ?? null,
                'created_by'        => auth()->id(),
            ]);

            $monthLabel = $rentReceipt->rent_month_label;
            $description = "Shop Rent Received - {$rentReceipt->shop_name} ({$monthLabel}) [{$rentReceipt->receipt_no}]";
            if (! empty($rentReceipt->remarks)) {
                $description .= " - {$rentReceipt->remarks}";
            }

            // Debit Cash/Bank Account (increases balance)
            $journalService->recordEntry(
                $rentReceipt,
                (int) $rentReceipt->account_id,
                $amount,
                0,
                $description,
                $date
            );

            // Credit Rental Income Account
            $journalService->recordEntry(
                $rentReceipt,
                $incomeAccountId,
                0,
                $amount,
                $description,
                $date
            );
        });

        return redirect()
            ->route('rent.receipts.index')
            ->with('success', 'Rent received and account balance updated successfully.');
    }

    public function update(Request $request, $id)
    {
        $branchId = $this->getBranchId();
        if (! $branchId) {
            return redirect()
                ->route('rent.receipts.index')
                ->with('error', 'Please select a specific branch from the top switcher before updating a rent entry.')
                ->withInput();
        }

        $validated = $request->validate([
            'shop_name'    => 'required|string|max:255',
            'rent_month'   => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'receipt_date' => 'required|date',
            'amount'       => 'required|numeric|gt:0',
            'account_id'   => 'required|exists:accounts,id',
            'remarks'      => 'nullable|string|max:1000',
        ]);

        $rentReceipt = RentReceipt::findOrFail($id);
        $account = Account::findOrFail($validated['account_id']);
        if ((int) $account->branch_id !== (int) $branchId) {
            return redirect()
                ->route('rent.receipts.index')
                ->with('error', 'Selected account does not belong to the active branch.')
                ->withInput();
        }

        DB::transaction(function () use ($validated, $rentReceipt, $branchId) {
            $balanceService = app(BalanceService::class);
            $journalService = app(JournalEntryService::class);

            // Reverse old journal entries (automatically reverts old Cash/Bank balance)
            $journalService->reverseEntriesForSource($rentReceipt);

            $incomeAccountId = $balanceService->getRentalIncomeAccountId($branchId);
            $amount = (float) $validated['amount'];
            $date = Carbon::parse($validated['receipt_date'])->format('Y-m-d');

            $rentReceipt->update([
                'branch_id'         => $branchId,
                'shop_name'         => trim($validated['shop_name']),
                'rent_month'        => $validated['rent_month'],
                'receipt_date'      => $date,
                'amount'            => $amount,
                'account_id'        => (int) $validated['account_id'],
                'income_account_id' => $incomeAccountId,
                'status'            => 'received',
                'remarks'           => $validated['remarks'] ?? null,
            ]);

            $monthLabel = $rentReceipt->rent_month_label;
            $description = "Shop Rent Received - {$rentReceipt->shop_name} ({$monthLabel}) [{$rentReceipt->receipt_no}]";
            if (! empty($rentReceipt->remarks)) {
                $description .= " - {$rentReceipt->remarks}";
            }

            // Re-post Debit Cash/Bank Account
            $journalService->recordEntry(
                $rentReceipt,
                (int) $rentReceipt->account_id,
                $amount,
                0,
                $description,
                $date
            );

            // Re-post Credit Rental Income Account
            $journalService->recordEntry(
                $rentReceipt,
                $incomeAccountId,
                0,
                $amount,
                $description,
                $date
            );
        });

        return redirect()
            ->route('rent.receipts.index')
            ->with('success', 'Rent receipt updated and account balance adjusted successfully.');
    }

    public function destroy($id)
    {
        $branchId = $this->getBranchId();
        if (! $branchId) {
            return redirect()
                ->route('rent.receipts.index')
                ->with('error', 'Please select a specific branch from the top switcher before deleting a rent entry.');
        }

        $rentReceipt = RentReceipt::findOrFail($id);

        DB::transaction(function () use ($rentReceipt) {
            $journalService = app(JournalEntryService::class);
            $journalService->reverseEntriesForSource($rentReceipt);
            $rentReceipt->delete();
        });

        return redirect()
            ->route('rent.receipts.index')
            ->with('success', 'Rent receipt deleted and account balance reverted successfully.');
    }
}
