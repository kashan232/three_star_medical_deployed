@extends('admin_panel.layout.app')
@section('title', 'Stock Adjustment / Edit')

@section('content')
    <style>
        .adj-header {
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
        .adj-header h4 { color: #fff; font-weight: 800; margin: 0; font-size: 1.4rem; }
        .adj-header p { color: #cbd5e1; margin: 0.25rem 0 0; font-size: 0.875rem; }

        .adj-kpi {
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
        .adj-kpi-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
            flex-shrink: 0;
        }
        .adj-kpi-value { font-size: 1.35rem; font-weight: 800; color: #0f172a; line-height: 1.2; }
        .adj-kpi-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #64748b; }

        .adj-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.04);
            overflow: hidden;
        }
        .badge-inc { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; font-weight: 700; padding: 0.25rem 0.65rem; border-radius: 999px; font-size: 0.75rem; }
        .badge-dec { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; font-weight: 700; padding: 0.25rem 0.65rem; border-radius: 999px; font-size: 0.75rem; }
    </style>

    <div class="main-content">
        <div class="main-content-inner">
            <div class="container-fluid py-4">

                @if (session('success'))
                    <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm mb-3" role="alert">
                        <i class="fas fa-check-circle me-2 mr-2"></i>{{ session('success') }}
                        <button type="button" class="close btn-close" data-dismiss="alert" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                @endif

                @if (session('error'))
                    <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm mb-3" role="alert">
                        <i class="fas fa-exclamation-circle me-2 mr-2"></i>{{ session('error') }}
                        <button type="button" class="close btn-close" data-dismiss="alert" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                @endif

                @if ($errors->any())
                    <div class="alert alert-danger border-0 shadow-sm mb-3">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="adj-header">
                    <div>
                        <h4><i class="fas fa-sliders-h me-2 mr-2"></i>Stock Adjustment / Edit</h4>
                        <p>Adjust batch quantities (+/-) while keeping Warehouse Stock, Batches, and Product Ledger synced.</p>
                    </div>
                    <div>
                        @if ($branchId)
                            <a href="{{ route('stock.adjustments.create') }}" class="btn btn-primary font-weight-bold fw-bold px-4 py-2 rounded-pill shadow">
                                <i class="fas fa-plus-circle me-1 mr-1"></i> Adjust / Edit Stock
                            </a>
                        @else
                            <button type="button" class="btn btn-secondary font-weight-bold fw-bold px-4 py-2 rounded-pill shadow" disabled title="Select a specific branch first">
                                <i class="fas fa-lock me-1 mr-1"></i> Adjust / Edit Stock
                            </button>
                        @endif
                    </div>
                </div>

                @if (! $branchId)
                    <div class="alert alert-warning border-0 shadow-sm mb-4">
                        <i class="fas fa-exclamation-triangle me-2 mr-2"></i>
                        <strong>All Branches Selected:</strong> Stock edit/adjust ya revert karne ke liye pehle top branch switcher se specific branch select karein.
                    </div>
                @endif

                {{-- KPIs --}}
                <div class="row g-3 mb-4">
                    <div class="col-md-4 mb-2">
                        <div class="adj-kpi">
                            <div class="adj-kpi-icon" style="background:#eff6ff; color:#1d4ed8;"><i class="fas fa-clipboard-list"></i></div>
                            <div>
                                <div class="adj-kpi-label">Total Adjustments</div>
                                <div class="adj-kpi-value">{{ $totalAdjustments }}</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 mb-2">
                        <div class="adj-kpi">
                            <div class="adj-kpi-icon" style="background:#dcfce7; color:#15803d;"><i class="fas fa-arrow-up"></i></div>
                            <div>
                                <div class="adj-kpi-label">Total Added (+)</div>
                                <div class="adj-kpi-value text-success">+{{ rtrim(rtrim(number_format($totalAdded, 2), '0'), '.') }} Pcs</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 mb-2">
                        <div class="adj-kpi">
                            <div class="adj-kpi-icon" style="background:#fee2e2; color:#b91c1c;"><i class="fas fa-arrow-down"></i></div>
                            <div>
                                <div class="adj-kpi-label">Total Reduced (-)</div>
                                <div class="adj-kpi-value text-danger">-{{ rtrim(rtrim(number_format($totalReduced, 2), '0'), '.') }} Pcs</div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Filters & History Table --}}
                <div class="adj-card">
                    <div class="p-3 border-bottom bg-light">
                        <form method="GET" action="{{ route('stock.adjustments.index') }}" class="row g-2 align-items-end">
                            <div class="col-md-3">
                                <label class="small font-weight-bold fw-bold text-muted mb-1">Search</label>
                                <input type="text" name="search" class="form-control form-control-sm" value="{{ $search }}" placeholder="ADJ #, product, lot, reason...">
                            </div>
                            <div class="col-md-2">
                                <label class="small font-weight-bold fw-bold text-muted mb-1">Type</label>
                                <select name="type" class="form-control form-select form-control-sm">
                                    <option value="">All</option>
                                    <option value="increase" {{ $type === 'increase' ? 'selected' : '' }}>Increase (+)</option>
                                    <option value="decrease" {{ $type === 'decrease' ? 'selected' : '' }}>Decrease (-)</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="small font-weight-bold fw-bold text-muted mb-1">From Date</label>
                                <input type="date" name="date_from" class="form-control form-control-sm" value="{{ $dateFrom }}">
                            </div>
                            <div class="col-md-2">
                                <label class="small font-weight-bold fw-bold text-muted mb-1">To Date</label>
                                <input type="date" name="date_to" class="form-control form-control-sm" value="{{ $dateTo }}">
                            </div>
                            <div class="col-md-3 d-flex gap-2">
                                <button type="submit" class="btn btn-primary btn-sm px-3 mr-2"><i class="fas fa-filter mr-1 me-1"></i>Filter</button>
                                <a href="{{ route('stock.adjustments.index') }}" class="btn btn-outline-secondary btn-sm px-3"><i class="fas fa-undo mr-1 me-1"></i>Reset</a>
                            </div>
                        </form>
                    </div>

                    <div class="table-responsive p-3">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light">
                                <tr>
                                    <th>ADJ #</th>
                                    <th>Date</th>
                                    <th>Branch</th>
                                    <th>Warehouse</th>
                                    <th>Product</th>
                                    <th>Batch / Lot</th>
                                    <th class="text-right text-end">Old Qty</th>
                                    <th class="text-right text-end">New Qty</th>
                                    <th class="text-center">Change</th>
                                    <th>Reason / Remarks</th>
                                    <th class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($adjustments as $adj)
                                    <tr>
                                        <td>
                                            <span class="font-weight-bold fw-bold text-dark">{{ $adj->adjustment_no }}</span>
                                            @if ($adj->createdBy)
                                                <div class="small text-muted">{{ $adj->createdBy->name }}</div>
                                            @endif
                                        </td>
                                        <td>{{ $adj->adjustment_date ? $adj->adjustment_date->format('d M, Y') : '-' }}</td>
                                        <td>
                                            <span class="badge bg-light text-dark border">{{ $adj->branch->name ?? 'N/A' }}</span>
                                        </td>
                                        <td>{{ $adj->warehouse->warehouse_name ?? 'N/A' }}</td>
                                        <td>
                                            <div class="font-weight-bold fw-bold text-dark">{{ $adj->product->item_name ?? 'N/A' }}</div>
                                            <small class="text-muted">{{ $adj->product->item_code ?? '' }}</small>
                                        </td>
                                        <td>
                                            @if ($adj->batch)
                                                <span class="badge bg-light text-primary border">{{ $adj->batch->batch_number ?: 'NO-BATCH' }}</span>
                                            @else
                                                <span class="text-muted">-</span>
                                            @endif
                                        </td>
                                        <td class="text-right text-end">{{ rtrim(rtrim(number_format((float) $adj->old_qty, 2, '.', ''), '0'), '.') }}</td>
                                        <td class="text-right text-end font-weight-bold fw-bold">{{ rtrim(rtrim(number_format((float) $adj->new_qty, 2, '.', ''), '0'), '.') }}</td>
                                        <td class="text-center">
                                            @if ($adj->type === 'increase')
                                                <span class="badge-inc">+{{ rtrim(rtrim(number_format((float) $adj->qty_change, 2, '.', ''), '0'), '.') }}</span>
                                            @else
                                                <span class="badge-dec">{{ rtrim(rtrim(number_format((float) $adj->qty_change, 2, '.', ''), '0'), '.') }}</span>
                                            @endif
                                        </td>
                                        <td class="small" style="max-width:220px;">
                                            <div class="font-weight-bold fw-bold text-dark">{{ $adj->reason }}</div>
                                            @if ($adj->remarks)
                                                <div class="text-muted">{{ $adj->remarks }}</div>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            @if ($branchId)
                                                <form action="{{ route('stock.adjustments.destroy', $adj->id) }}" method="POST" style="display:inline;" onsubmit="return confirm('Revert {{ $adj->adjustment_no }}? This will restore the previous batch and warehouse stock.');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Revert Adjustment">
                                                        <i class="fas fa-undo"></i>
                                                    </button>
                                                </form>
                                            @else
                                                <span class="btn btn-sm btn-light border text-muted" style="cursor:not-allowed;" title="Select a specific branch to revert">
                                                    <i class="fas fa-lock"></i>
                                                </span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="11" class="text-center py-5 text-muted">
                                            <i class="fas fa-sliders-h fa-2x mb-2 d-block text-secondary"></i>
                                            No stock adjustments recorded yet.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </div>
@endsection
