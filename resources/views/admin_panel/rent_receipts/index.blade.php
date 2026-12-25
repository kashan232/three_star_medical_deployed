@extends('admin_panel.layout.app')
@section('title', 'Rent Receiving (Shop Rent)')

@section('content')
    <style>
        .rent-header {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            border-radius: 16px;
            padding: 1.5rem 2rem;
            color: #fff;
            box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.2);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .rent-header h4 {
            color: #fff;
            font-weight: 800;
            margin: 0;
            font-size: 1.4rem;
        }
        .rent-header p {
            color: #cbd5e1;
            margin: 0.25rem 0 0;
            font-size: 0.875rem;
        }
        .rent-kpi {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem;
            display: flex;
            align-items: center;
            gap: 1rem;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.04);
            height: 100%;
        }
        .rent-kpi-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            flex-shrink: 0;
        }
        .rent-kpi-value {
            font-size: 1.35rem;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.2;
        }
        .rent-kpi-label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #64748b;
        }
        .rent-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.04);
            overflow: hidden;
        }
        .badge-received {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #bbf7d0;
            font-weight: 700;
            font-size: 0.7rem;
            padding: 0.25rem 0.6rem;
            border-radius: 999px;
        }
        .badge-month {
            background: #eff6ff;
            color: #1d4ed8;
            border: 1px solid #dbeafe;
            font-weight: 700;
            font-size: 0.75rem;
            padding: 0.25rem 0.6rem;
            border-radius: 8px;
        }
        /* Modern ERP Modal Styling */
        .rent-modal .modal-content {
            border: 0;
            border-radius: 18px;
            overflow: hidden;
            box-shadow: 0 25px 50px -12px rgba(15, 23, 42, 0.35);
        }
        .rent-modal-header {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .rent-modal-header.edit-header {
            background: linear-gradient(135deg, #1e40af 0%, #3b82f6 100%);
        }
        .rent-modal-icon {
            width: 40px;
            height: 40px;
            border-radius: 11px;
            background: rgba(16, 185, 129, 0.18);
            color: #34d399;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            margin-right: 0.85rem;
            flex-shrink: 0;
        }
        .rent-modal-header.edit-header .rent-modal-icon {
            background: rgba(255, 255, 255, 0.2);
            color: #ffffff;
        }
        .rent-modal-title {
            color: #ffffff;
            font-size: 1.1rem;
            font-weight: 700;
            margin: 0;
            line-height: 1.2;
        }
        .rent-modal-subtitle {
            color: #cbd5e1;
            font-size: 0.78rem;
            margin: 0.15rem 0 0;
        }
        .rent-modal-header.edit-header .rent-modal-subtitle {
            color: #dbeafe;
        }
        .rent-modal-close {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            border: 0;
            background: rgba(255, 255, 255, 0.12);
            color: #f8fafc;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
            line-height: 1;
            cursor: pointer;
            transition: background 0.15s ease;
        }
        .rent-modal-close:hover {
            background: rgba(255, 255, 255, 0.24);
        }
        .rent-modal .modal-body {
            padding: 1.5rem;
            background: #ffffff;
        }
        .rent-modal-label {
            font-size: 0.76rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #475569;
            margin-bottom: 0.4rem;
            display: block;
        }
        .rent-modal-input,
        .rent-modal .form-control,
        .rent-modal .form-select {
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.9rem;
            color: #0f172a;
            background-color: #f8fafc;
            transition: all 0.15s ease;
        }
        .rent-modal input.form-control,
        .rent-modal select.form-control,
        .rent-modal select.form-select {
            height: 42px;
        }
        .rent-modal textarea.form-control {
            padding: 0.65rem 0.85rem;
            resize: vertical;
        }
        .rent-modal .form-control:focus,
        .rent-modal .form-select:focus {
            background-color: #ffffff;
            border-color: #4f46e5;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.14);
            outline: none;
        }
        .rent-modal .input-group-text {
            height: 42px;
            border: 1px solid #cbd5e1;
            background-color: #f1f5f9;
            color: #475569;
            font-weight: 700;
            font-size: 0.85rem;
            border-radius: 10px 0 0 10px;
            border-right: 0;
        }
        .rent-modal .input-group .form-control,
        .rent-modal .input-group .form-select {
            border-radius: 0 10px 10px 0;
        }
        .rent-modal-footer {
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            padding: 1rem 1.5rem;
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 0.65rem;
        }
        .rent-btn-cancel {
            background: #ffffff;
            color: #475569;
            border: 1px solid #cbd5e1;
            border-radius: 999px;
            padding: 0.52rem 1.35rem;
            font-weight: 600;
            font-size: 0.875rem;
            transition: all 0.15s ease;
        }
        .rent-btn-cancel:hover {
            background: #f1f5f9;
            color: #0f172a;
        }
        .rent-btn-save {
            background: linear-gradient(135deg, #059669 0%, #10b981 100%);
            color: #ffffff;
            border: 0;
            border-radius: 999px;
            padding: 0.55rem 1.5rem;
            font-weight: 700;
            font-size: 0.875rem;
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
            transition: all 0.15s ease;
        }
        .rent-btn-save:hover {
            background: linear-gradient(135deg, #047857 0%, #059669 100%);
            color: #ffffff;
            transform: translateY(-1px);
        }
        .rent-btn-update {
            background: linear-gradient(135deg, #1d4ed8 0%, #3b82f6 100%);
            color: #ffffff;
            border: 0;
            border-radius: 999px;
            padding: 0.55rem 1.5rem;
            font-weight: 700;
            font-size: 0.875rem;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.28);
            transition: all 0.15s ease;
        }
        .rent-btn-update:hover {
            background: linear-gradient(135deg, #1e40af 0%, #2563eb 100%);
            color: #ffffff;
            transform: translateY(-1px);
        }
    </style>

    <div class="main-content">
        <div class="main-content-inner">
            <div class="container-fluid py-4">

                @if (session('success'))
                    <div class="alert alert-success alert-dismissible fade show shadow-sm border-0 mb-3" role="alert">
                        <i class="fas fa-check-circle me-2"></i>{{ session('success') }}
                        <button type="button" class="close btn-close" data-dismiss="alert" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                @endif

                @if (session('error'))
                    <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0 mb-3" role="alert">
                        <i class="fas fa-exclamation-circle me-2"></i>{{ session('error') }}
                        <button type="button" class="close btn-close" data-dismiss="alert" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                @endif

                @if ($errors->any())
                    <div class="alert alert-danger shadow-sm border-0 mb-3">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- Header --}}
                <div class="rent-header">
                    <div>
                        <h4><i class="fas fa-building me-2"></i>Rent Receiving (Shop Rent)</h4>
                        <p>Record monthly shop rent received — automatically adds amount to selected Cash/Bank account and saves journal entry.</p>
                    </div>
                    <div>
                        @if ($branchId)
                            <button type="button" class="btn btn-success font-weight-bold fw-bold px-4 py-2 rounded-pill shadow" onclick="openCreateRentModal()">
                                <i class="fas fa-plus-circle me-1 mr-1"></i> Receive Rent
                            </button>
                        @else
                            <button type="button" class="btn btn-secondary font-weight-bold fw-bold px-4 py-2 rounded-pill shadow" disabled title="Select a specific branch first">
                                <i class="fas fa-lock me-1 mr-1"></i> Receive Rent
                            </button>
                        @endif
                    </div>
                </div>

                @if (! $branchId)
                    <div class="alert alert-warning border-0 shadow-sm mb-4" role="alert">
                        <i class="fas fa-exclamation-triangle me-2 mr-2"></i>
                        <strong>All Branches Selected:</strong> Rent receive, edit, ya delete karne ke liye pehle top branch switcher se ek specific branch select karein. Har branch ka rent usi branch ke account mein alag record hota hai.
                    </div>
                @endif

                {{-- KPI Cards --}}
                <div class="row g-3 mb-4">
                    <div class="col-md-4 mb-2">
                        <div class="rent-kpi">
                            <div class="rent-kpi-icon" style="background:#dcfce7; color:#15803d;">
                                <i class="fas fa-calendar-check"></i>
                            </div>
                            <div>
                                <div class="rent-kpi-label">{{ $selectedMonthLabel }} Rent Received</div>
                                <div class="rent-kpi-value">Rs. {{ number_format($monthTotal, 2) }}</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 mb-2">
                        <div class="rent-kpi">
                            <div class="rent-kpi-icon" style="background:#eff6ff; color:#1d4ed8;">
                                <i class="fas fa-wallet"></i>
                            </div>
                            <div>
                                <div class="rent-kpi-label">Total Rent Received (All Time)</div>
                                <div class="rent-kpi-value">Rs. {{ number_format($overallTotal, 2) }}</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 mb-2">
                        <div class="rent-kpi">
                            <div class="rent-kpi-icon" style="background:#fef3c7; color:#b45309;">
                                <i class="fas fa-receipt"></i>
                            </div>
                            <div>
                                <div class="rent-kpi-label">Total Entries</div>
                                <div class="rent-kpi-value">{{ $totalEntries }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Filter Bar & Table --}}
                <div class="rent-card">
                    <div class="p-3 border-bottom bg-light">
                        <form method="GET" action="{{ route('rent.receipts.index') }}" class="row g-2 align-items-end">
                            <div class="col-md-3">
                                <label class="small font-weight-bold fw-bold text-muted mb-1">Filter by Month</label>
                                <input type="month" name="rent_month" class="form-control form-control-sm" value="{{ $filterMonth }}">
                            </div>
                            <div class="col-md-5">
                                <label class="small font-weight-bold fw-bold text-muted mb-1">Search (Shop / Receipt # / Account / Remarks)</label>
                                <input type="text" name="search" class="form-control form-control-sm" value="{{ $search }}" placeholder="Search shop rent entries...">
                            </div>
                            <div class="col-md-4 d-flex gap-2">
                                <button type="submit" class="btn btn-primary btn-sm px-3 mr-2">
                                    <i class="fas fa-filter mr-1 me-1"></i> Filter
                                </button>
                                <a href="{{ route('rent.receipts.index') }}" class="btn btn-outline-secondary btn-sm px-3">
                                    <i class="fas fa-undo mr-1 me-1"></i> Reset
                                </a>
                            </div>
                        </form>
                    </div>

                    <div class="table-responsive p-3">
                        <table class="table table-hover align-middle mb-0" id="rentTable">
                            <thead class="bg-light">
                                <tr>
                                    <th>Receipt #</th>
                                    <th>Branch</th>
                                    <th>Shop Rent</th>
                                    <th>Rent Month</th>
                                    <th>Receive Date</th>
                                    <th>Received In Account</th>
                                    <th class="text-right text-end">Amount (PKR)</th>
                                    <th>Remarks</th>
                                    <th class="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($rentReceipts as $rent)
                                    <tr>
                                        <td>
                                            <span class="font-weight-bold fw-bold text-dark">{{ $rent->receipt_no }}</span>
                                            @if ($rent->createdBy)
                                                <div class="small text-muted">{{ $rent->createdBy->name }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="badge bg-light text-dark border" style="font-size: 0.72rem;">
                                                <i class="fas fa-code-branch me-1 mr-1 text-primary"></i>{{ $rent->branch->name ?? 'N/A' }}
                                            </span>
                                        </td>
                                        <td>
                                            <div class="font-weight-bold fw-bold text-dark">{{ $rent->shop_name }}</div>
                                        </td>
                                        <td>
                                            <span class="badge-month">{{ $rent->rent_month_label }}</span>
                                            <span class="badge-received ms-1 ml-1">Received</span>
                                        </td>
                                        <td>{{ $rent->receipt_date ? $rent->receipt_date->format('d M, Y') : '-' }}</td>
                                        <td>
                                            <span class="text-primary font-weight-bold fw-bold">
                                                <i class="fas fa-university me-1 mr-1 small"></i>{{ $rent->account->title ?? 'N/A' }}
                                            </span>
                                        </td>
                                        <td class="text-right text-end font-weight-bold fw-bold text-success">
                                            Rs. {{ number_format((float) $rent->amount, 2) }}
                                        </td>
                                        <td class="small text-muted" style="max-width: 220px;">
                                            {{ $rent->remarks ?: '-' }}
                                        </td>
                                        <td class="text-center text-nowrap">
                                            @if ($branchId)
                                                <button type="button"
                                                    class="btn btn-sm btn-outline-primary mr-1 me-1"
                                                    title="Edit Rent Entry"
                                                    data-id="{{ $rent->id }}"
                                                    data-receipt-no="{{ $rent->receipt_no }}"
                                                    data-shop-name="{{ $rent->shop_name }}"
                                                    data-rent-month="{{ $rent->rent_month }}"
                                                    data-receipt-date="{{ $rent->receipt_date ? $rent->receipt_date->format('Y-m-d') : '' }}"
                                                    data-amount="{{ (float) $rent->amount }}"
                                                    data-account-id="{{ $rent->account_id }}"
                                                    data-remarks="{{ $rent->remarks }}"
                                                    onclick="openEditRentModal(this)">
                                                    <i class="fas fa-edit"></i>
                                                </button>

                                                <form action="{{ route('rent.receipts.destroy', $rent->id) }}" method="POST" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete {{ $rent->receipt_no }}? This will revert Rs. {{ number_format((float) $rent->amount, 2) }} from {{ addslashes($rent->account->title ?? 'the account') }}.');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete & Revert Entry">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </button>
                                                </form>
                                            @else
                                                <span class="btn btn-sm btn-light border text-muted" style="cursor:not-allowed;" title="Select a specific branch to edit or delete">
                                                    <i class="fas fa-lock"></i>
                                                </span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="9" class="text-center py-5 text-muted">
                                            <i class="fas fa-building fa-2x mb-2 d-block text-secondary"></i>
                                            No rent entries found. {{ $branchId ? 'Click "Receive Rent" to add your first entry.' : 'Select a specific branch from the top switcher to receive rent.' }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                            @if ($rentReceipts->isNotEmpty())
                                <tfoot>
                                    <tr class="bg-light font-weight-bold fw-bold">
                                        <td colspan="6" class="text-right text-end">Showing Total:</td>
                                        <td class="text-right text-end text-success">Rs. {{ number_format((float) $rentReceipts->sum('amount'), 2) }}</td>
                                        <td colspan="2"></td>
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </div>

    {{-- Receive Rent Modal --}}
    <div class="modal fade rent-modal" id="createRentModal" tabindex="-1" role="dialog" aria-labelledby="createRentModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
            <div class="modal-content">
                <form method="POST" action="{{ route('rent.receipts.store') }}">
                    @csrf
                    <div class="rent-modal-header">
                        <div class="d-flex align-items-center">
                            <div class="rent-modal-icon">
                                <i class="fas fa-hand-holding-usd"></i>
                            </div>
                            <div>
                                <h5 class="rent-modal-title" id="createRentModalLabel">Receive Shop Rent</h5>
                                <p class="rent-modal-subtitle">Enter monthly rent details and select Cash/Bank account</p>
                            </div>
                        </div>
                        <button type="button" class="rent-modal-close" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close" onclick="$('#createRentModal').modal('hide')">&times;</button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="rent-modal-label">Shop Rent / Shop Name <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-store"></i></span>
                                    <input type="text" name="shop_name" class="form-control" required placeholder="e.g. Shop #1, Main Office Rent" value="{{ old('shop_name') }}">
                                </div>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="rent-modal-label">Rent Month <span class="text-danger">*</span></label>
                                <input type="month" name="rent_month" class="form-control" required value="{{ old('rent_month', now()->format('Y-m')) }}">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="rent-modal-label">Receive Date <span class="text-danger">*</span></label>
                                <input type="date" name="receipt_date" class="form-control" required value="{{ old('receipt_date', now()->toDateString()) }}">
                            </div>
                            <div class="col-md-5 mb-3">
                                <label class="rent-modal-label">Rent Amount (PKR) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text">Rs.</span>
                                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control font-weight-bold fw-bold" required placeholder="0.00" value="{{ old('amount') }}">
                                </div>
                            </div>
                            <div class="col-md-7 mb-3">
                                <label class="rent-modal-label">Receive In Account (Cash / Bank) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-university"></i></span>
                                    <select name="account_id" class="form-control form-select" required>
                                        <option value="">-- Select Cash / Bank Account --</option>
                                        @foreach ($accounts as $acc)
                                            <option value="{{ $acc->id }}" {{ (string) old('account_id') === (string) $acc->id ? 'selected' : '' }}>
                                                {{ $acc->title }} (Bal: Rs. {{ number_format((float) ($acc->current_balance ?? 0), 2) }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="col-12 mb-1">
                                <label class="rent-modal-label">Remarks <span class="text-muted font-weight-normal fw-normal text-lowercase">(optional)</span></label>
                                <textarea name="remarks" class="form-control" rows="2" placeholder="e.g. Monthly shop rent received in cash">{{ old('remarks') }}</textarea>
                            </div>
                        </div>
                    </div>
                    <div class="rent-modal-footer">
                        <button type="button" class="rent-btn-cancel" data-dismiss="modal" data-bs-dismiss="modal" onclick="$('#createRentModal').modal('hide')">Cancel</button>
                        <button type="submit" class="rent-btn-save">
                            <i class="fas fa-check-circle me-1 mr-1"></i> Save & Receive Rent
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Edit Rent Modal --}}
    <div class="modal fade rent-modal" id="editRentModal" tabindex="-1" role="dialog" aria-labelledby="editRentModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
            <div class="modal-content">
                <form method="POST" id="editRentForm" action="">
                    @csrf
                    @method('PUT')
                    <div class="rent-modal-header edit-header">
                        <div class="d-flex align-items-center">
                            <div class="rent-modal-icon">
                                <i class="fas fa-edit"></i>
                            </div>
                            <div>
                                <h5 class="rent-modal-title" id="editRentModalLabel">Edit Rent Entry <span id="editReceiptNoTitle"></span></h5>
                                <p class="rent-modal-subtitle">Update rent amount, date, or receiving account</p>
                            </div>
                        </div>
                        <button type="button" class="rent-modal-close" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close" onclick="$('#editRentModal').modal('hide')">&times;</button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="rent-modal-label">Shop Rent / Shop Name <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-store"></i></span>
                                    <input type="text" name="shop_name" id="edit_shop_name" class="form-control" required>
                                </div>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="rent-modal-label">Rent Month <span class="text-danger">*</span></label>
                                <input type="month" name="rent_month" id="edit_rent_month" class="form-control" required>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="rent-modal-label">Receive Date <span class="text-danger">*</span></label>
                                <input type="date" name="receipt_date" id="edit_receipt_date" class="form-control" required>
                            </div>
                            <div class="col-md-5 mb-3">
                                <label class="rent-modal-label">Rent Amount (PKR) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text">Rs.</span>
                                    <input type="number" step="0.01" min="0.01" name="amount" id="edit_amount" class="form-control font-weight-bold fw-bold" required>
                                </div>
                            </div>
                            <div class="col-md-7 mb-3">
                                <label class="rent-modal-label">Receive In Account (Cash / Bank) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-university"></i></span>
                                    <select name="account_id" id="edit_account_id" class="form-control form-select" required>
                                        <option value="">-- Select Cash / Bank Account --</option>
                                        @foreach ($accounts as $acc)
                                            <option value="{{ $acc->id }}">
                                                {{ $acc->title }} (Bal: Rs. {{ number_format((float) ($acc->current_balance ?? 0), 2) }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="col-12 mb-1">
                                <label class="rent-modal-label">Remarks <span class="text-muted font-weight-normal fw-normal text-lowercase">(optional)</span></label>
                                <textarea name="remarks" id="edit_remarks" class="form-control" rows="2"></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="rent-modal-footer">
                        <button type="button" class="rent-btn-cancel" data-dismiss="modal" data-bs-dismiss="modal" onclick="$('#editRentModal').modal('hide')">Cancel</button>
                        <button type="submit" class="rent-btn-update">
                            <i class="fas fa-save me-1 mr-1"></i> Update Rent Entry
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@section('js')
    <script>
        function openCreateRentModal() {
            $('#createRentModal').modal('show');
        }

        function openEditRentModal(btn) {
            const $btn = $(btn);
            const id = $btn.data('id');
            const updateUrl = "{{ url('/rent-receipts') }}/" + id;

            $('#editRentForm').attr('action', updateUrl);
            $('#editReceiptNoTitle').text('(' + ($btn.data('receipt-no') || '') + ')');
            $('#edit_shop_name').val($btn.data('shop-name') || '');
            $('#edit_rent_month').val($btn.data('rent-month') || '');
            $('#edit_receipt_date').val($btn.data('receipt-date') || '');
            $('#edit_amount').val($btn.data('amount') || '');
            $('#edit_account_id').val(String($btn.data('account-id') || ''));
            $('#edit_remarks').val($btn.data('remarks') || '');

            $('#editRentModal').modal('show');
        }

        @if ($errors->any() && $branchId)
            $(document).ready(function () {
                $('#createRentModal').modal('show');
            });
        @endif
    </script>
@endsection
