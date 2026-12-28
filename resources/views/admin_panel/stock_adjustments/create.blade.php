@extends('admin_panel.layout.app')
@section('title', 'Adjust / Edit Stock')

@section('content')
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        .adj-page-header {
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
        .adj-page-header h4 { color: #fff; font-weight: 800; margin: 0; font-size: 1.4rem; }
        .adj-page-header p { color: #cbd5e1; margin: 0.25rem 0 0; font-size: 0.875rem; }

        .adj-form-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.05);
            overflow: hidden;
        }
        .adj-form-card-header {
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            padding: 1rem 1.5rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 0.75rem;
        }
        .adj-form-card-header h5 {
            margin: 0;
            font-weight: 700;
            color: #0f172a;
            font-size: 1rem;
        }
        .adj-form-card-body {
            padding: 1.75rem;
        }
        .adj-label {
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #475569;
            margin-bottom: 0.4rem;
            display: block;
        }
        .adj-input,
        .adj-form-card .form-control,
        .adj-form-card .form-select {
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.92rem;
            color: #0f172a;
            background-color: #f8fafc;
            transition: all 0.15s ease;
        }
        .adj-form-card input.form-control,
        .adj-form-card select.form-control,
        .adj-form-card select.form-select {
            height: 44px;
        }
        .adj-form-card .form-control:focus,
        .adj-form-card .form-select:focus {
            background-color: #fff;
            border-color: #4f46e5;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.14);
            outline: none;
        }

        /* Product Modal Trigger Button (no conflicting .product-select-btn class) */
        .adj-product-btn {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            min-height: 44px;
            padding: 0.45rem 0.9rem;
            background: #f8fafc;
            color: #475569;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.92rem;
            text-align: left;
            cursor: pointer;
            transition: all 0.15s ease;
            gap: 0.5rem;
        }
        .adj-product-btn:hover {
            border-color: #2563eb;
            background: #eff6ff;
            color: #1d4ed8;
        }
        .adj-product-btn.has-value {
            background: #fff;
            border-color: #2563eb;
            color: #0f172a;
            font-weight: 700;
        }
        .adj-product-btn .prod-text {
            flex: 1;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .adj-product-btn .prod-meta {
            display: block;
            font-size: 0.74rem;
            font-weight: 500;
            color: #64748b;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .adj-stat-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1rem 1.25rem;
            text-align: center;
        }
        .adj-stat-label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #64748b;
            margin-bottom: 0.3rem;
        }
        .adj-stat-val {
            font-size: 1.5rem;
            font-weight: 800;
            line-height: 1.25;
        }
        .adj-stat-sub {
            font-size: 0.74rem;
            color: #64748b;
            margin-top: 0.15rem;
            min-height: 1rem;
        }

        /* Product Details Card */
        .adj-detail-panel {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 14px;
            padding: 1.15rem 1.25rem;
            margin-bottom: 1.25rem;
        }
        .adj-detail-meta-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(135px, 1fr));
            gap: 0.65rem;
            margin-bottom: 1rem;
        }
        .adj-detail-chip {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 0.5rem 0.75rem;
        }
        .adj-detail-chip-label {
            font-size: 0.66rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #64748b;
        }
        .adj-detail-chip-val {
            font-size: 0.86rem;
            font-weight: 700;
            color: #0f172a;
            word-break: break-word;
        }
        .wh-stock-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.35rem 0.75rem;
            border-radius: 999px;
            border: 1px solid #cbd5e1;
            background: #fff;
            font-size: 0.78rem;
            font-weight: 600;
            color: #334155;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .wh-stock-pill:hover { border-color: #2563eb; color: #1d4ed8; }
        .wh-stock-pill.active { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
        .adj-batches-table tr.batch-row { cursor: pointer; }
        .adj-batches-table tr.batch-row:hover td { background: #eff6ff !important; }
        .adj-batches-table tr.batch-row.selected-batch td { background: #dbeafe !important; font-weight: 600; }

        .adj-mode-group {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        .adj-mode-btn {
            flex: 1;
            min-width: 130px;
            padding: 0.55rem 0.9rem;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            background: #f8fafc;
            color: #334155;
            font-size: 0.84rem;
            font-weight: 700;
            cursor: pointer;
            text-align: center;
            transition: all 0.15s ease;
        }
        .adj-mode-btn:hover { border-color: #64748b; background: #fff; }
        .adj-mode-btn.active-set { background: #1d4ed8; border-color: #1d4ed8; color: #fff; box-shadow: 0 3px 10px rgba(29, 78, 216, 0.25); }
        .adj-mode-btn.active-add { background: #059669; border-color: #059669; color: #fff; box-shadow: 0 3px 10px rgba(5, 150, 105, 0.25); }
        .adj-mode-btn.active-sub { background: #dc2626; border-color: #dc2626; color: #fff; box-shadow: 0 3px 10px rgba(220, 38, 38, 0.25); }

        .adj-form-footer {
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            padding: 1.15rem 1.75rem;
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 0.75rem;
        }
        .adj-btn-cancel {
            background: #fff;
            color: #475569;
            border: 1px solid #cbd5e1;
            border-radius: 999px;
            padding: 0.6rem 1.5rem;
            font-weight: 600;
            font-size: 0.9rem;
            text-decoration: none;
        }
        .adj-btn-cancel:hover { background: #f1f5f9; color: #0f172a; text-decoration: none; }
        .adj-btn-save {
            background: linear-gradient(135deg, #2563eb 0%, #4f46e5 100%);
            color: #fff;
            border: 0;
            border-radius: 999px;
            padding: 0.65rem 1.85rem;
            font-weight: 700;
            font-size: 0.9rem;
            box-shadow: 0 4px 12px rgba(79, 70, 229, 0.3);
            cursor: pointer;
        }
        .adj-btn-save:hover {
            background: linear-gradient(135deg, #1d4ed8 0%, #4338ca 100%);
        }
        .branch-pill {
            background: #e0f2fe;
            color: #0369a1;
            border: 1px solid #bae6fd;
            border-radius: 999px;
            padding: 0.25rem 0.85rem;
            font-size: 0.78rem;
            font-weight: 700;
        }
    </style>

    <div class="main-content">
        <div class="main-content-inner">
            <div class="container-fluid py-4">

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

                <div class="adj-page-header">
                    <div>
                        <h4><i class="fas fa-sliders-h me-2 mr-2"></i>Adjust / Edit Stock Quantity</h4>
                        <p>Select warehouse, product from catalogue, and batch to update physical stock accurately.</p>
                    </div>
                    <a href="{{ route('stock.adjustments.index') }}" class="btn btn-outline-light rounded-pill px-4 font-weight-bold fw-bold">
                        <i class="fas fa-arrow-left me-1 mr-1"></i> Back to Adjustments
                    </a>
                </div>

                <form method="POST" action="{{ route('stock.adjustments.store') }}" id="adjustStockForm">
                    @csrf
                    <div class="adj-form-card">
                        <div class="adj-form-card-header">
                            <h5><i class="fas fa-edit text-primary me-2 mr-2"></i>Adjustment Details</h5>
                            <span class="branch-pill">
                                <i class="fas fa-code-branch me-1 mr-1"></i>Branch: {{ $branchName }}
                            </span>
                        </div>

                        <div class="adj-form-card-body">
                            <div class="row">
                                <div class="col-md-4 mb-3">
                                    <label class="adj-label">Warehouse <span class="text-danger">*</span></label>
                                    <select name="warehouse_id" id="adj_warehouse_id" class="form-control form-select" required onchange="loadProductBatches()">
                                        <option value="">-- Select Warehouse --</option>
                                        @foreach ($warehouses as $wh)
                                            <option value="{{ $wh->id }}" {{ (string) old('warehouse_id') === (string) $wh->id ? 'selected' : '' }}>
                                                {{ $wh->warehouse_name }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="col-md-5 mb-3">
                                    <label class="adj-label">Product <span class="text-danger">*</span></label>
                                    <input type="hidden" name="product_id" id="adj_product_id" value="{{ old('product_id') }}">
                                    <button type="button" id="adj_product_btn" class="adj-product-btn" onclick="openProductPicker()">
                                        <span id="adj_product_label" class="prod-text">
                                            <i class="bi bi-search me-1 mr-1"></i> Click to Select Product from Catalogue...
                                        </span>
                                        <i class="bi bi-chevron-down text-muted flex-shrink-0"></i>
                                    </button>
                                </div>

                                <div class="col-md-3 mb-3">
                                    <label class="adj-label">Adjustment Date <span class="text-danger">*</span></label>
                                    <input type="date" name="adjustment_date" class="form-control" required value="{{ old('adjustment_date', now()->toDateString()) }}">
                                </div>

                                {{-- Live Full Product Details Panel (shown after selecting a product) --}}
                                <div class="col-12" id="productDetailsPanel" style="display:none;">
                                    <div class="adj-detail-panel">
                                        <div class="d-flex justify-content-between align-items-center flex-wrap mb-2" style="gap: 0.5rem;">
                                            <div class="font-weight-bold fw-bold text-dark">
                                                <i class="fas fa-box-open text-primary me-1 mr-1"></i>
                                                <span id="det_name">-</span>
                                                <span class="badge bg-primary text-white ms-2 ml-2" id="det_code">-</span>
                                            </div>
                                            <div class="small font-weight-bold fw-bold text-success">
                                                Total Branch Stock: <span id="det_branch_stock">0 Pcs</span>
                                            </div>
                                        </div>

                                        <div class="adj-detail-meta-grid">
                                            <div class="adj-detail-chip">
                                                <div class="adj-detail-chip-label">Category</div>
                                                <div class="adj-detail-chip-val" id="det_category">-</div>
                                            </div>
                                            <div class="adj-detail-chip">
                                                <div class="adj-detail-chip-label">Brand</div>
                                                <div class="adj-detail-chip-val" id="det_brand">-</div>
                                            </div>
                                            <div class="adj-detail-chip">
                                                <div class="adj-detail-chip-label">HS Code</div>
                                                <div class="adj-detail-chip-val" id="det_hs_code">-</div>
                                            </div>
                                            <div class="adj-detail-chip">
                                                <div class="adj-detail-chip-label">Pack Size / UOM</div>
                                                <div class="adj-detail-chip-val" id="det_pack">-</div>
                                            </div>
                                            <div class="adj-detail-chip">
                                                <div class="adj-detail-chip-label">Buy Price / Pc</div>
                                                <div class="adj-detail-chip-val" id="det_buy_price">0.00</div>
                                            </div>
                                            <div class="adj-detail-chip">
                                                <div class="adj-detail-chip-label">Sale Price / Pc</div>
                                                <div class="adj-detail-chip-val" id="det_sale_price">0.00</div>
                                            </div>
                                        </div>

                                        <div class="mb-2">
                                            <div class="small font-weight-bold fw-bold text-muted text-uppercase mb-1">Stock by Warehouse (click to switch):</div>
                                            <div id="det_warehouse_pills" class="d-flex flex-wrap" style="gap: 0.5rem;"></div>
                                        </div>

                                        <div class="mt-3">
                                            <div class="small font-weight-bold fw-bold text-muted text-uppercase mb-1">Batches in Selected Warehouse (click row to edit):</div>
                                            <div class="table-responsive bg-white rounded border">
                                                <table class="table table-sm table-hover mb-0 adj-batches-table">
                                                    <thead class="bg-light">
                                                        <tr>
                                                            <th>Lot / Batch #</th>
                                                            <th>Mfg Date</th>
                                                            <th>Expiry Date</th>
                                                            <th>Source</th>
                                                            <th>Status</th>
                                                            <th class="text-right text-end">Received</th>
                                                            <th class="text-right text-end">Remaining</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody id="det_batches_tbody">
                                                        <tr><td colspan="7" class="text-center text-muted py-2">No batches found.</td></tr>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label class="adj-label">Batch / Lot</label>
                                    <select name="product_batch_id" id="adj_batch_id" class="form-control form-select" onchange="onBatchChange()">
                                        <option value="">+ Create New Adjustment Batch</option>
                                    </select>
                                </div>

                                <div class="col-md-3 mb-3 new-batch-fields">
                                    <label class="adj-label">New Lot / Batch # <span class="text-muted text-lowercase font-weight-normal">(optional)</span></label>
                                    <input type="text" name="batch_number" id="adj_batch_number" class="form-control" placeholder="Leave blank for NO-BATCH" value="{{ old('batch_number') }}">
                                </div>

                                <div class="col-md-3 mb-3 new-batch-fields">
                                    <label class="adj-label">Expiry Date <span class="text-muted text-lowercase font-weight-normal">(optional)</span></label>
                                    <input type="date" name="exp_date" id="adj_exp_date" class="form-control" value="{{ old('exp_date') }}">
                                </div>

                                {{-- Live Stock Preview --}}
                                <div class="col-12 mb-4 mt-1">
                                    <div class="row">
                                        <div class="col-md-4 mb-2 mb-md-0">
                                            <div class="adj-stat-box">
                                                <div class="adj-stat-label">Warehouse Total Stock</div>
                                                <div class="adj-stat-val text-primary" id="lbl_wh_total">0</div>
                                                <div class="adj-stat-sub" id="lbl_wh_sub">&nbsp;</div>
                                            </div>
                                        </div>
                                        <div class="col-md-4 mb-2 mb-md-0">
                                            <div class="adj-stat-box">
                                                <div class="adj-stat-label">Current Batch Qty</div>
                                                <div class="adj-stat-val text-dark" id="lbl_old_qty">0</div>
                                                <div class="adj-stat-sub" id="lbl_old_sub">&nbsp;</div>
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="adj-stat-box">
                                                <div class="adj-stat-label">Difference (+/-)</div>
                                                <div class="adj-stat-val text-secondary" id="lbl_diff">0</div>
                                                <div class="adj-stat-sub" id="lbl_diff_sub">&nbsp;</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-12 mb-3">
                                    <label class="adj-label">Adjustment Mode <span class="text-danger">*</span></label>
                                    <input type="hidden" name="adjustment_mode" id="adj_mode" value="{{ old('adjustment_mode', 'set') }}">
                                    <div class="adj-mode-group">
                                        <button type="button" class="adj-mode-btn active-set" data-mode="set" onclick="setAdjMode('set')">
                                            <i class="fas fa-equals me-1 mr-1"></i> Set Exact Qty
                                        </button>
                                        <button type="button" class="adj-mode-btn" data-mode="add" onclick="setAdjMode('add')">
                                            <i class="fas fa-plus-circle me-1 mr-1"></i> Add Stock (+)
                                        </button>
                                        <button type="button" class="adj-mode-btn" data-mode="subtract" onclick="setAdjMode('subtract')">
                                            <i class="fas fa-minus-circle me-1 mr-1"></i> Subtract Stock (-)
                                        </button>
                                    </div>
                                </div>

                                <div class="col-md-4 mb-3">
                                    <label class="adj-label" id="lbl_qty_input">New Exact Qty (Pieces) <span class="text-danger">*</span></label>
                                    <input type="number" step="0.01" min="0" name="new_qty" id="adj_new_qty" class="form-control font-weight-bold fw-bold" required placeholder="0" value="{{ old('new_qty', 0) }}" oninput="updateDiffPreview()">
                                </div>

                                <div class="col-md-8 mb-3">
                                    <label class="adj-label">Reason <span class="text-danger">*</span></label>
                                    <select name="reason" id="adj_reason" class="form-control form-select" required>
                                        <option value="">-- Select Reason --</option>
                                        <option value="Physical Count Correction" {{ old('reason') === 'Physical Count Correction' ? 'selected' : '' }}>Physical Count Correction</option>
                                        <option value="Damaged / Broken Stock" {{ old('reason') === 'Damaged / Broken Stock' ? 'selected' : '' }}>Damaged / Broken Stock</option>
                                        <option value="Expired Stock Removal" {{ old('reason') === 'Expired Stock Removal' ? 'selected' : '' }}>Expired Stock Removal</option>
                                        <option value="Lost / Missing Stock" {{ old('reason') === 'Lost / Missing Stock' ? 'selected' : '' }}>Lost / Missing Stock</option>
                                        <option value="Found Extra Stock" {{ old('reason') === 'Found Extra Stock' ? 'selected' : '' }}>Found Extra Stock</option>
                                        <option value="Manual Correction" {{ old('reason') === 'Manual Correction' ? 'selected' : '' }}>Manual Correction</option>
                                    </select>
                                </div>

                                <div class="col-12 mb-1">
                                    <label class="adj-label">Remarks <span class="text-muted text-lowercase font-weight-normal">(optional)</span></label>
                                    <textarea name="remarks" class="form-control" rows="3" placeholder="Additional notes for audit trail...">{{ old('remarks') }}</textarea>
                                </div>
                            </div>
                        </div>

                        <div class="adj-form-footer">
                            <a href="{{ route('stock.adjustments.index') }}" class="adj-btn-cancel">Cancel</a>
                            <button type="submit" class="adj-btn-save">
                                <i class="fas fa-check-circle me-1 mr-1"></i> Save Stock Adjustment
                            </button>
                        </div>
                    </div>
                </form>

            </div>
        </div>
    </div>

    {{-- Reusable ERP Product Catalogue Modal (Same as Sale & GRN) --}}
    @include('admin_panel.components.product_select_modal')
@endsection

@section('js')
    <script>
        let currentBatchQty = 0;
        let currentWhTotal = 0;
        let lastFetchedBatches = [];

        function setAdjMode(mode) {
            $('#adj_mode').val(mode);
            $('.adj-mode-btn').removeClass('active-set active-add active-sub');
            if (mode === 'add') {
                $('.adj-mode-btn[data-mode="add"]').addClass('active-add');
                $('#lbl_qty_input').html('Qty to Add (+ Pieces) <span class="text-danger">*</span>');
            } else if (mode === 'subtract') {
                $('.adj-mode-btn[data-mode="subtract"]').addClass('active-sub');
                $('#lbl_qty_input').html('Qty to Subtract (- Pieces) <span class="text-danger">*</span>');
            } else {
                $('.adj-mode-btn[data-mode="set"]').addClass('active-set');
                $('#lbl_qty_input').html('New Exact Qty (Pieces) <span class="text-danger">*</span>');
            }
            updateDiffPreview();
        }

        function openProductPicker() {
            const currentId = $('#adj_product_id').val();
            ERPProductModal.open({
                singleSelect: true,
                priceField: 'purchase',
                selectedIds: currentId ? [parseInt(currentId)] : [],
                onSelect: function (products) {
                    if (!products || !products.length) return;
                    setSelectedProduct(products[0]);
                }
            });
        }

        function setSelectedProduct(p) {
            $('#adj_product_id').val(p.id);
            const code = p.item_code ? p.item_code : '';
            const ppb = p.pieces_per_box ? ` | Pack: ${p.pieces_per_box}` : '';
            $('#adj_product_btn').addClass('has-value');
            $('#adj_product_label').html(
                `<span>${p.item_name || ''}</span>` +
                `<span class="prod-meta">${code}${ppb}</span>`
            );
            loadProductBatches(true);
        }

        function switchWarehouse(whId) {
            $('#adj_warehouse_id').val(String(whId));
            loadProductBatches(false);
        }

        function selectBatchRow(batchId) {
            $('#adj_batch_id').val(String(batchId));
            onBatchChange();
        }

        function loadProductBatches(allowAutoWh = false) {
            const whId = $('#adj_warehouse_id').val();
            const prodId = $('#adj_product_id').val();
            const $sel = $('#adj_batch_id');

            $sel.html('<option value="">+ Create New Adjustment Batch</option>');
            $('#lbl_wh_total').text('0');
            $('#lbl_wh_sub').html('&nbsp;');
            currentBatchQty = 0;
            lastFetchedBatches = [];

            if (!prodId) {
                $('#productDetailsPanel').hide();
                onBatchChange();
                return;
            }

            const params = { product_id: prodId };
            if (!allowAutoWh && whId) {
                params.warehouse_id = whId;
            } else if (whId) {
                params.warehouse_id = whId;
            }

            $.get("{{ route('stock.adjustments.batches') }}", params).done(function (res) {
                // Auto-select warehouse if user had not chosen one yet
                if (!whId && res.resolved_warehouse_id) {
                    $('#adj_warehouse_id').val(String(res.resolved_warehouse_id));
                }

                // Populate Product Details Panel
                if (res.product) {
                    const pr = res.product;
                    $('#det_name').text(pr.item_name || '-');
                    $('#det_code').text(pr.item_code || '-');
                    $('#det_category').text(pr.category || '-');
                    $('#det_brand').text(pr.brand || '-');
                    $('#det_hs_code').text(pr.hs_code || '-');
                    let packText = `${pr.unit || 'Piece'} (1x${pr.pieces_per_box || 1})`;
                    if (pr.packings && pr.packings.length > 0) {
                        packText += ' • ' + pr.packings.map(u => `${u.name}`).join(', ');
                    }
                    $('#det_pack').text(packText);
                    $('#det_buy_price').text('Rs. ' + Number(pr.purchase_price || 0).toFixed(2));
                    $('#det_sale_price').text('Rs. ' + Number(pr.sale_price || 0).toFixed(2));
                    $('#det_branch_stock').text(`${res.total_branch_stock ?? 0} Pcs (${res.total_branch_display || '0 Pcs'})`);
                    $('#productDetailsPanel').slideDown(150);
                }

                // Warehouse Stock Breakdown Pills
                const activeWhId = String($('#adj_warehouse_id').val() || '');
                let pillsHtml = '';
                if (res.warehouse_stocks && res.warehouse_stocks.length > 0) {
                    res.warehouse_stocks.forEach(function (ws) {
                        const isActive = String(ws.warehouse_id) === activeWhId ? 'active' : '';
                        pillsHtml += `<button type="button" class="wh-stock-pill ${isActive}" onclick="switchWarehouse(${ws.warehouse_id})">` +
                            `<i class="fas fa-warehouse"></i> ${ws.warehouse_name}: <strong>${ws.total_pieces} Pcs</strong>` +
                            `</button>`;
                    });
                } else {
                    pillsHtml = '<span class="small text-muted">No warehouses found in this branch.</span>';
                }
                $('#det_warehouse_pills').html(pillsHtml);

                // Warehouse Total Stat
                currentWhTotal = parseFloat(res.total_warehouse_stock) || 0;
                $('#lbl_wh_total').text(currentWhTotal);
                $('#lbl_wh_sub').text(res.total_wh_display || '0 Pcs');

                // Populate Batches Dropdown & Table
                lastFetchedBatches = res.batches || [];
                let rowsHtml = '';
                if (lastFetchedBatches.length > 0) {
                    lastFetchedBatches.forEach(function (b) {
                        $sel.append(`<option value="${b.id}" data-qty="${b.qty_remaining}" data-display="${b.boxes_display}">${b.label}</option>`);
                        const stCls = b.status === 'active' ? 'bg-success text-white' : (b.status === 'expired' ? 'bg-danger text-white' : 'bg-secondary text-white');
                        rowsHtml += `<tr class="batch-row" data-batch-id="${b.id}" onclick="selectBatchRow(${b.id})">` +
                            `<td><span class="badge bg-light text-primary border">${b.batch_number}</span></td>` +
                            `<td>${b.mfg_date || '-'}</td>` +
                            `<td>${b.exp_label || 'No Expiry'}</td>` +
                            `<td class="text-capitalize">${(b.source_type || '').replace('_', ' ')}</td>` +
                            `<td><span class="badge ${stCls}">${b.status}</span></td>` +
                            `<td class="text-right text-end">${b.qty_received}</td>` +
                            `<td class="text-right text-end font-weight-bold fw-bold">${b.qty_remaining} <small class="text-muted">(${b.boxes_display})</small></td>` +
                            `</tr>`;
                    });
                    $sel.val(String(lastFetchedBatches[0].id));
                } else {
                    rowsHtml = '<tr><td colspan="7" class="text-center text-muted py-2">No batches in this warehouse — fill New Lot / Expiry below to add stock.</td></tr>';
                }
                $('#det_batches_tbody').html(rowsHtml);

                onBatchChange();
            });
        }

        function onBatchChange() {
            const $opt = $('#adj_batch_id').find('option:selected');
            const batchId = $('#adj_batch_id').val();

            $('#det_batches_tbody tr.batch-row').removeClass('selected-batch');

            if (batchId) {
                currentBatchQty = parseFloat($opt.attr('data-qty')) || 0;
                const disp = $opt.attr('data-display') || '';
                $('.new-batch-fields').hide();
                $('#adj_new_qty').val(currentBatchQty);
                $('#lbl_old_sub').text(disp || (currentBatchQty + ' Pcs'));
                $(`#det_batches_tbody tr.batch-row[data-batch-id="${batchId}"]`).addClass('selected-batch');
            } else {
                currentBatchQty = 0;
                $('.new-batch-fields').show();
                $('#lbl_old_sub').text('New Batch');
            }

            $('#lbl_old_qty').text(currentBatchQty);
            updateDiffPreview();
        }

        function updateDiffPreview() {
            const rawVal = parseFloat($('#adj_new_qty').val());
            const mode = $('#adj_mode').val() || 'set';
            const $lbl = $('#lbl_diff');
            const $sub = $('#lbl_diff_sub');

            if (isNaN(rawVal)) {
                $lbl.text('0').removeClass('text-success text-danger').addClass('text-secondary');
                $sub.html('&nbsp;');
                return;
            }

            let finalBatchQty = currentBatchQty;
            if (mode === 'add') {
                finalBatchQty = Math.round((currentBatchQty + rawVal) * 100) / 100;
            } else if (mode === 'subtract') {
                finalBatchQty = Math.round((currentBatchQty - rawVal) * 100) / 100;
            } else {
                finalBatchQty = rawVal;
            }

            const diff = Math.round((finalBatchQty - currentBatchQty) * 100) / 100;
            const newWhTotal = Math.round((currentWhTotal + diff) * 100) / 100;

            $lbl.removeClass('text-success text-danger text-secondary');
            if (finalBatchQty < 0) {
                $lbl.text(String(diff)).addClass('text-danger');
                $sub.text('Invalid: exceeds current batch qty!');
            } else if (diff > 0) {
                $lbl.text('+' + diff).addClass('text-success');
                $sub.text(`Batch: ${currentBatchQty} → ${finalBatchQty} | WH: ${newWhTotal}`);
            } else if (diff < 0) {
                $lbl.text(String(diff)).addClass('text-danger');
                $sub.text(`Batch: ${currentBatchQty} → ${finalBatchQty} | WH: ${newWhTotal}`);
            } else {
                $lbl.text('0').addClass('text-secondary');
                $sub.text('No Change');
            }
        }

        $('#adjustStockForm').on('submit', function (e) {
            if (!$('#adj_product_id').val()) {
                e.preventDefault();
                if (typeof Swal !== 'undefined') {
                    Swal.fire('Product Required', 'Please select a product from the catalogue first.', 'warning');
                } else {
                    alert('Please select a product from the catalogue first.');
                }
                return false;
            }
        });

        $(document).ready(function () {
            onBatchChange();
        });
    </script>
@endsection
