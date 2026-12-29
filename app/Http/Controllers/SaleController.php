<?php

namespace App\Http\Controllers;

use App\Http\Traits\BranchScoped;
use App\Models\Account;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Product;
use App\Models\PriceLog;
use App\Models\ProductBatch;
use App\Models\ProductBooking;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\Stock;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\AdvanceTaxCalculator;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    use BranchScoped;

    public function index(Request $request)
    {
        if ($request->mode == 'so') {
            return $this->orderIndex();
        }

        return $this->receiptIndex();
    }

    public function orderIndex()
    {
        $branchId = $this->getBranchId();
        $sales = Sale::with(['customer_relation', 'items.product', 'returns', 'payments', 'createdBy'])
            ->whereIn('sale_status', ['draft', 'in_delivery'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest()
            ->get();

        return view('admin_panel.sale.sale_order.index', compact('sales'));
    }

    public function receiptIndex()
    {
        $branchId = $this->getBranchId();
        $sales = Sale::with(['customer_relation', 'items.product', 'returns', 'payments', 'createdBy'])
            ->whereIn('sale_status', ['post', 'un-post'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest()
            ->get();

        return view('admin_panel.sale.sale_receipt_note.index', compact('sales'));
    }

    public function addsale(Request $request)
    {
        $branchId = $this->getBranchId();

        if (! $branchId) {
            $redirectRoute = $request->mode == 'so' ? 'sale.order.index' : 'sale.receipt.index';
            return redirect()->route($redirectRoute)->with('error', 'Please select a specific branch from the top switcher before creating a sale transaction. Operations cannot be performed under "All Branches".');
        }

        $Customer = Customer::when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
        $Warehouse = Warehouse::when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
        $sales = Sale::with(['customer_relation', 'items.product'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();
        $nextInvoice = Sale::generateInvoiceNo($branchId, $request->mode == 'so' ? 'SO-' : 'SIN-');

        // Filter accounts (Cash/Bank) for Payment Voucher
        $accounts = app(\App\Services\BalanceService::class)->getPaymentAccounts();

        // Fetch active employees with 'is_sale_officer' designation for commission attribution
        $employees = \App\Models\Hr\Employee::active()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereHas('designation', function ($q) {
                $q->where('is_sale_officer', 1);
            })
            ->orderBy('first_name')
            ->get();

        $dcNotesRaw = \App\Models\DeliveryNote::with(['sale', 'customer', 'items.product', 'items.saleItem', 'items.uom'])
            ->where(function($query) {
                $query->whereHas('sale', function($q) {
                    $q->whereIn('sale_status', ['delivered', 'in_delivery']);
                })
                ->orWhere(function($q) {
                    $q->where('delivery_type', 'advance')
                      ->whereNull('sale_id');
                });
            })
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest()
            ->get();

        $dcNotes = collect();
        
        // Group DCs that have a sale_id (Standard flow)
        $standardGroups = $dcNotesRaw->whereNotNull('sale_id')->groupBy('sale_id');
        foreach ($standardGroups as $saleId => $group) {
            $firstDc = $group->first();
            $virtualDc = new \stdClass();
            $virtualDc->id = $firstDc->id;
            $virtualDc->dc_no = $group->pluck('dc_no')->implode(', ');
            $virtualDc->delivery_date = $firstDc->delivery_date;
            $virtualDc->customer_id = $firstDc->customer_id;
            $virtualDc->sale_id = $firstDc->sale_id;
            $virtualDc->sale = $firstDc->sale;
            $virtualDc->customer = $firstDc->customer;
            
            $allItems = collect();
            foreach($group as $dc) {
                $allItems = $allItems->concat($dc->items);
            }
            $virtualDc->items = $allItems;
            $virtualDc->net_amount = $group->sum('net_amount');
            $virtualDc->is_advance = false;
            
            $dcNotes->push($virtualDc);
        }

        // Add Advance DCs individually
        $advanceDcs = $dcNotesRaw->where('delivery_type', 'advance')->whereNull('sale_id');
        foreach ($advanceDcs as $dc) {
            $virtualDc = new \stdClass();
            $virtualDc->id = $dc->id;
            $virtualDc->dc_no = $dc->dc_no;
            $virtualDc->delivery_date = $dc->delivery_date;
            $virtualDc->customer_id = $dc->customer_id;
            $virtualDc->sale_id = null;
            $virtualDc->sale = null;
            $virtualDc->customer = $dc->customer;
            $virtualDc->items = $dc->items;
            $virtualDc->net_amount = $dc->net_amount;
            $virtualDc->is_advance = true;
            
            $dcNotes->push($virtualDc);
        }

        return view('admin_panel.sale.sale_receipt_note.create', compact('Warehouse', 'Customer', 'nextInvoice', 'accounts', 'employees', 'sales', 'dcNotes'));
    }

    public function searchpname(Request $request)
    {
        $q = $request->get('q');
        $warehouseId = $request->get('warehouse_id');

        if (!$warehouseId) {
            $branchId = $this->getBranchId();
            $defaultWh = Warehouse::when($branchId, fn($q) => $q->where('branch_id', $branchId))->first();
            $warehouseId = $defaultWh ? $defaultWh->id : 1;
        }

        $products = Product::with(['brand', 'packings'])
            ->leftJoin('warehouse_stocks', function ($join) use ($warehouseId) {
                $join->on('products.id', '=', 'warehouse_stocks.product_id')
                    ->where('warehouse_stocks.warehouse_id', $warehouseId);
            })
            ->where(function ($query) use ($q) {
                $query->where('products.item_name', 'like', "%{$q}%")
                    ->orWhere('products.item_code', 'like', "%{$q}%")
                    ->orWhere('products.barcode_path', 'like', "%{$q}%");
            })
            ->select(
                'products.*',
                'warehouse_stocks.total_pieces as wh_stock',
                'warehouse_stocks.quantity as wh_box_qty'
            )
            ->limit(50)
            ->get()
            ->map(function ($product) {
                // Robust Calculation for Search Dropdown
                $ppb = $product->pieces_per_box > 0 ? $product->pieces_per_box : 1;
                $boxQty = (float) $product->wh_box_qty;
                $calcPieces = $boxQty * $ppb;

                // If calculated pieces from boxes differs from stored pieces, trust boxes
                if (abs($calcPieces - $product->wh_stock) > 0.1) {
                    $product->wh_stock = $calcPieces;
                }

                return $product;
            });

        return response()->json($products);
    }

    public function store(Request $request)
    {
        $sale = new Sale;
        if ($request->filled('draft_id')) {
            $sale = Sale::find($request->draft_id) ?? new Sale;
        }

        return $this->processSale($request, $sale);
    }

    public function edit(Sale $sale)
    {
        //
    }

    public function getDcDetails($id)
    {
        $dc = \App\Models\DeliveryNote::with(['items.product.packings', 'items.saleItem', 'customer', 'sale.employee', 'sale.items.product.packings'])->findOrFail($id);
        
        // Format dates cleanly as YYYY-MM-DD
        $dc->delivery_date_formatted = $dc->delivery_date ? \Carbon\Carbon::parse($dc->delivery_date)->format('Y-m-d') : '';
        $dc->so_date_formatted = ($dc->sale && ($dc->sale->so_date ?? $dc->sale->sale_date)) ? \Carbon\Carbon::parse($dc->sale->so_date ?? $dc->sale->sale_date)->format('Y-m-d') : '';
        $dc->sale_date_formatted = ($dc->sale && $dc->sale->sale_date) ? \Carbon\Carbon::parse($dc->sale->sale_date)->format('Y-m-d') : '';
        
        $dc->customer_name = $dc->customer->customer_name ?? '';
        $dc->employee_id = $dc->sale->employee_id ?? '';
        $dc->employee_name = ($dc->sale && $dc->sale->employee) ? trim(($dc->sale->employee->first_name ?? '') . ' ' . ($dc->sale->employee->last_name ?? '')) : '';
        $dc->commission_percentage = $dc->sale->commission_percentage ?? 0;

        // If this DC is part of a sale that has multiple DCs, fetch all items across those DCs
        if ($dc->sale_id) {
            $allDcs = \App\Models\DeliveryNote::where('sale_id', $dc->sale_id)
                ->where('status', '!=', 'cancelled')
                ->with(['items.product.packings', 'items.saleItem'])
                ->get();
            $allItems = collect();
            foreach ($allDcs as $d) {
                $allItems = $allItems->concat($d->items);
            }
            $dc->setRelation('items', $allItems);
            $dc->grouped_dc_no = $allDcs->pluck('dc_no')->implode(', ');
        } else {
            $dc->grouped_dc_no = $dc->dc_no;
        }

        // Enrich each DC item with dc_item_id and parent SO item's tax/discount/UOM metadata
        $dc->items->transform(function ($dci) {
            $si = $dci->saleItem;
            $dci->dc_item_id = $dci->id;
            if ($si) {
                $dci->gst_percent = (float) ($si->gst_percent ?? 0);
                $dci->inc_tax = (float) ($si->inc_tax ?? 0);
                $dci->adv_tax = (float) ($si->adv_tax ?? 0);
                $dci->uom_factor = (float) ($si->uom_factor ?? 1);
                if (!$dci->uom_id && $si->uom_id) {
                    $dci->uom_id = $si->uom_id;
                }
                if ((float) ($dci->price ?? 0) <= 0 && (float) ($si->price ?? 0) > 0) {
                    $dci->price = (float) $si->price;
                }
                // Proportional discount if partial DC, or exact discount if full
                $siPcs = max(1, (float) ($si->total_pieces ?? 1));
                $ratio = min(1, ((float) $dci->total_pieces) / $siPcs);
                $dci->discount_amount = round(((float) ($si->discount_amount ?? 0)) * $ratio, 2);
                $dci->discount_percent = (float) ($si->discount_percent ?? 0);
            }
            return $dci;
        });

        return response()->json($dc);
    }

    public function getDraftDetails($id)
    {
        $sale = Sale::with(['items.product.packings', 'items.batches', 'customer_relation', 'employee'])->findOrFail($id);
        
        $sale->so_date_formatted = ($sale->so_date ?? $sale->sale_date) ? \Carbon\Carbon::parse($sale->so_date ?? $sale->sale_date)->format('Y-m-d') : '';
        $sale->sale_date_formatted = $sale->sale_date ? \Carbon\Carbon::parse($sale->sale_date)->format('Y-m-d') : '';
        $sale->dc_date_formatted = $sale->dc_date ? \Carbon\Carbon::parse($sale->dc_date)->format('Y-m-d') : '';
        
        $sale->customer_name = $sale->customer_relation->customer_name ?? '';
        $sale->employee_name = $sale->employee ? trim(($sale->employee->first_name ?? '') . ' ' . ($sale->employee->last_name ?? '')) : '';

        $sale->items->transform(function ($item) {
            $firstBatch = $item->batches->first();
            $item->batch_id = $firstBatch->id ?? null;
            $item->lot_number = $firstBatch->batch_number ?? '';
            $item->exp_date = ($firstBatch && $firstBatch->exp_date) ? $firstBatch->exp_date->format('Y-m-d') : '';
            return $item;
        });

        return response()->json($sale);
    }

    public function convertFromBooking($id)
    {
        $branchId = $this->getBranchId();
        if (! $branchId) {
            return redirect()->back()->with('error', 'Please select a specific branch from the top switcher before converting a booking.');
        }

        $booking = ProductBooking::findOrFail($id);
        $customers = Customer::when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
        $products = explode(',', $booking->product);
        $codes = explode(',', $booking->product_code);
        $brands = explode(',', $booking->brand);
        $units = explode(',', $booking->unit);
        $prices = explode(',', $booking->per_price);
        $discounts = explode(',', $booking->per_discount);
        $qtys = explode(',', $booking->qty);
        $totals = explode(',', $booking->per_total);
        $colors_json = json_decode($booking->color, true);

        $items = [];
        foreach ($products as $index => $p) {
            $product = Product::where('item_name', trim($p))
                ->orWhere('item_code', trim($codes[$index] ?? ''))
                ->first();

            $items[] = [
                'product_id' => $product->id ?? '',
                'item_name' => $product->item_name ?? $p,
                'item_code' => $product->item_code ?? ($codes[$index] ?? ''),
                'uom' => $product->brand->name ?? ($brands[$index] ?? ''),
                'unit' => $product->unit_id ?? ($units[$index] ?? ''),
                'price' => floatval($prices[$index] ?? 0),
                'discount' => floatval($discounts[$index] ?? 0),
                'qty' => intval($qtys[$index] ?? 1),
                'total' => floatval($totals[$index] ?? 0),
                'color' => isset($colors_json[$index]) ? json_decode($colors_json[$index], true) : [],
            ];
        }

        return view('admin_panel.sale.booking_edit', [
            'Customer' => $customers,
            'booking' => $booking,
            'bookingItems' => $items,
        ]);
    }

    public function saleretun($id)
    {
        $sale = Sale::with(['items.product.unit', 'items.product.brand', 'customer_relation'])->findOrFail($id);
        $branchId = $this->getBranchId() ?? $sale->branch_id;
        $customers = Customer::when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
        $items = $this->_getSaleItems($sale);

        // Get Cash/Bank accounts for payment voucher
        $accounts = app(\App\Services\BalanceService::class)->getPaymentAccounts();

        // Calculate return deadline from database settings
        $returnDeadlineDays = \App\Models\SystemSetting::get('return_deadline_days', 30);
        $returnDeadline = $sale->created_at->copy()->addDays($returnDeadlineDays);
        $isWithinDeadline = now()->lte($returnDeadline);

        // Get already returned quantities for this sale
        $alreadyReturned = \App\Models\SaleReturn::where('sale_id', $sale->id)
            ->whereIn('return_status', ['approved', 'completed'])
            ->get();

        // Calculate max returnable for each item
        foreach ($items as &$item) {
            $returned = 0;
            foreach ($alreadyReturned as $return) {
                $returnProductIds = explode(',', $return->product_code);
                $returnQtys = explode(',', $return->qty);

                foreach ($returnProductIds as $idx => $code) {
                    if (trim($code) === $item['item_code']) {
                        $returned += (float) ($returnQtys[$idx] ?? 0);
                    }
                }
            }

            $item['already_returned'] = $returned;
            $item['max_returnable'] = max(0, $item['qty'] - $returned);
        }

        return view('admin_panel.sale.return.create', [
            'sale' => $sale,
            'Customer' => $customers,
            'saleItems' => $items,
            'accounts' => $accounts,
            'returnDeadline' => $returnDeadline,
            'isWithinDeadline' => $isWithinDeadline,
            'returnDeadlineDays' => $returnDeadlineDays,
        ]);
    }

    public function storeSaleReturn(Request $request)
    {
        // Validation
        $request->validate([
            'sale_id' => 'required|exists:sales,id',
            'customer' => 'required|exists:customers,id',
            'product_id' => 'required|array|min:1',
            'qty' => 'required|array',
            'payment_account_id' => 'required|array|min:1',
            'payment_amount' => 'required|array|min:1',
            'quality_status' => 'nullable|in:good,damaged,defective,pending_inspection',
        ]);

        // Load the sale
        $sale = Sale::findOrFail($request->sale_id);

        // --- VALIDATION 1: Return Deadline Policy ---
        $returnDeadlineDays = \App\Models\SystemSetting::get('return_deadline_days', 30);

        // Check if returns are disabled (0 days = no returns allowed)
        if ($returnDeadlineDays == 0) {
            return back()->with('error', 'Returns are currently disabled by store policy.');
        }

        $returnDeadline = $sale->created_at->copy()->addDays($returnDeadlineDays);
        $isWithinDeadline = now()->lte($returnDeadline);

        // Check if return is past deadline
        if (! $isWithinDeadline) {
            $user = auth()->user();
            $isSuperAdmin = $user->hasRole('Super Admin');
            $canApprovePastDeadline = $user->can_approve_past_deadline_returns ?? false;

            // Only Super Admin or users with special permission can approve past deadline returns
            if (! $isSuperAdmin && ! $canApprovePastDeadline) {
                $daysLate = now()->diffInDays($returnDeadline);

                return back()->with('error', "Return period expired! This sale is {$daysLate} days past the {$returnDeadlineDays}-day return deadline (Sale Date: {$sale->created_at->format('d-M-Y')}). Only Super Admin can approve past deadline returns.");
            }

            // Log that this is a past-deadline return approved by authorized user
            \Log::info("Past deadline return approved by {$user->name} (ID: {$user->id}) for Sale #{$sale->id}");
        }

        // --- VALIDATION 2: Partial Return - Prevent returning more than sold ---
        $product_ids = $request->product_id ?? [];
        $quantities = $request->qty ?? [];

        // Get already returned quantities
        $alreadyReturned = \App\Models\SaleReturn::where('sale_id', $sale->id)
            ->whereIn('return_status', ['approved', 'completed', 'pending']) // Include pending to prevent duplicate submissions
            ->get();

        foreach ($product_ids as $index => $product_id) {
            $returnQty = (float) ($quantities[$index] ?? 0);

            if ($returnQty <= 0) {
                continue;
            }

            // Find original sale item
            $saleItem = $sale->items->where('product_id', $product_id)->first();

            if (! $saleItem) {
                return back()->with('error', "Product ID {$product_id} was not found in the original sale.");
            }

            // Calculate already returned quantity for this product
            $previouslyReturned = 0;
            foreach ($alreadyReturned as $return) {
                $returnProductIds = $request->product_id;
                $returnQtys = explode(',', $return->qty);

                // Match by product_id in the combined string
                $productCodes = explode(',', $return->product_code);
                foreach ($productCodes as $idx => $code) {
                    $product = \App\Models\Product::where('item_code', trim($code))->first();
                    if ($product && $product->id == $product_id) {
                        $previouslyReturned += (float) ($returnQtys[$idx] ?? 0);
                    }
                }
            }

            $maxReturnable = $saleItem->total_pieces - $previouslyReturned;

            if ($returnQty > $maxReturnable) {
                $productName = $saleItem->product_name ?? "Product #{$product_id}";

                return back()->with('error', "Cannot return {$returnQty} pieces of '{$productName}'. Maximum returnable: {$maxReturnable} pieces (Sold: {$saleItem->total_pieces}, Already Returned: {$previouslyReturned}).");
            }
        }

        DB::beginTransaction();

        try {
            $warehouseId = (int) ($request->input('warehouse_id', 1));

            $product_names = $request->product ?? [];
            $product_codes = $request->item_code ?? [];
            $brands = $request->uom ?? [];
            $units = $request->unit ?? [];
            $prices = $request->price ?? [];
            $discounts = $request->item_disc ?? [];
            $totals = $request->total ?? [];
            $colors = $request->color ?? [];

            $combined_products = $combined_codes = $combined_brands = $combined_units = [];
            $combined_prices = $combined_discounts = $combined_qtys = $combined_totals = $combined_colors = [];

            $jsonItems = [];
            $total_items = 0;

            // Process each returned item logic
            foreach ($product_ids as $index => $product_id) {
                $qty = max(0.0, (float) ($quantities[$index] ?? 0));
                $price = max(0.0, (float) ($prices[$index] ?? 0));

                if (! $product_id || $qty <= 0) {
                    continue;
                }

                // Add to JSON structure for later processing
                $jsonItems[] = [
                    'product_id' => $product_id,
                    'qty' => $qty,
                    'price' => $price,
                ];

                $combined_products[] = $product_names[$index] ?? '';
                $combined_codes[] = $product_codes[$index] ?? '';
                $combined_brands[] = $brands[$index] ?? '';
                $combined_units[] = $units[$index] ?? '';
                $combined_prices[] = $price;
                $combined_discounts[] = $discounts[$index] ?? 0;
                $combined_qtys[] = $qty;
                $combined_totals[] = $totals[$index] ?? 0;

                $decodedColor = $colors[$index] ?? [];
                $combined_colors[] = is_array($decodedColor) ? json_encode($decodedColor) : json_encode((array) json_decode($decodedColor, true));

                // NOTE: Stock updates are now deferred to the approval step
                $total_items += $qty;
            }

            // Prepare Payment Details
            $paymentAccountIds = $request->payment_account_id ?? [];
            $paymentAmounts = $request->payment_amount ?? [];
            $jsonPayments = [];

            foreach ($paymentAccountIds as $idx => $id) {
                if (($paymentAmounts[$idx] ?? 0) > 0) {
                    $jsonPayments[] = ['account_id' => $id, 'amount' => $paymentAmounts[$idx]];
                }
            }

            // Create Sale Return Record
            $saleReturn = new SaleReturn;
            $saleReturn->sale_id = $request->sale_id;
            $saleReturn->customer = $request->customer;
            $saleReturn->reference = $request->reference;
            $saleReturn->product = implode(',', $combined_products);
            $saleReturn->product_code = implode(',', $combined_codes);
            $saleReturn->brand = implode(',', $combined_brands);
            $saleReturn->unit = implode(',', $combined_units);
            $saleReturn->per_price = implode(',', $combined_prices);
            $saleReturn->per_discount = implode(',', $combined_discounts);
            $saleReturn->qty = implode(',', $combined_qtys);
            $saleReturn->per_total = implode(',', $combined_totals);
            $saleReturn->color = json_encode($combined_colors);
            $saleReturn->total_amount_Words = $request->total_amount_Words;
            $saleReturn->total_bill_amount = $request->total_subtotal;
            $saleReturn->total_extradiscount = $request->total_extra_cost;
            $saleReturn->total_net = $request->total_net;
            $saleReturn->cash = $request->cash;
            $saleReturn->card = $request->card;
            $saleReturn->change = $request->change;
            $saleReturn->total_items = $total_items;
            $saleReturn->return_note = $request->return_note;

            // Store comprehensive data for later processing
            $saleReturn->refund_details = json_encode([
                'items' => $jsonItems,
                'payments' => $jsonPayments,
                'warehouse_id' => $warehouseId,
                'customer_id' => $request->customer,
                'total_net' => $request->total_net,
            ]);

            // --- WORKFLOW STATUS FIELDS ---
            $autoApproveThreshold = \App\Models\SystemSetting::get('return_auto_approve_threshold', 0);
            $returnAmount = (float) $request->total_net;
            $requireApproval = \App\Models\SystemSetting::get('return_require_approval', true);

            if (($autoApproveThreshold > 0 && $returnAmount <= $autoApproveThreshold) || ! $requireApproval) {
                $saleReturn->return_status = 'approved';
                // Dates set in _processApproval
            } else {
                $saleReturn->return_status = 'pending';
            }

            // Quality Status
            $saleReturn->quality_status = $request->quality_status ?? 'pending_inspection';
            if ($request->quality_status && in_array($request->quality_status, ['good', 'damaged', 'defective'])) {
                $saleReturn->inspected_by = auth()->id();
            }

            // Return Deadline
            $saleReturn->return_deadline = $returnDeadline;
            $saleReturn->is_within_deadline = $isWithinDeadline;

            $saleReturn->save();

            // If Approved, process transactions immediately
            if ($saleReturn->return_status === 'approved') {
                $this->_processApproval($saleReturn);
            }

            DB::commit();

            // Create notification for super admins
            try {
                \App\Models\SystemNotification::createSaleReturnNotification($saleReturn, $sale);
            } catch (\Exception $e) {
                \Log::error('Notification creation failed: '.$e->getMessage());
                // Don't fail the return process if notification fails
            }

            return redirect()->route('sale.index')->with('success', 'Sale return processed successfully with journal entries and payment voucher.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Sale Return Error: '.$e->getMessage());

            return back()->with('error', 'Sale return failed: '.$e->getMessage());
        }
    }

    public function salereturnview()
    {
        $branchId = $this->getBranchId();
        $SaleReturns = SaleReturn::with(['sale.customer_relation', 'customer_relation'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('created_at', 'desc')
            ->get();

        // Calculate stats
        $stats = [
            'total' => $SaleReturns->count(),
            'pending' => $SaleReturns->where('return_status', 'pending')->count(),
            'approved' => $SaleReturns->where('return_status', 'approved')->count(),
            'rejected' => $SaleReturns->where('return_status', 'rejected')->count(),
            'completed' => $SaleReturns->where('return_status', 'completed')->count(),
        ];

        return view('admin_panel.sale.return.index', compact('SaleReturns', 'stats'));
    }

    /**
     * Approve a sale return
     */
    public function approveReturn($id)
    {
        try {
            $return = SaleReturn::findOrFail($id);

            // Check if already processed
            if ($return->return_status !== 'pending') {
                return back()->with('error', 'This return has already been processed.');
            }

            DB::beginTransaction();

            // If we have refund_details, it means we used the new workflow where
            // actions were deferred until approval.
            if (! empty($return->refund_details)) {
                $this->_processApproval($return);
            } else {
                // Legacy support: If no refund_details, it means stock/accounting
                // were likely done at creation time (old behavior), so just update status.
                $return->return_status = 'approved';
                $return->approved_by = auth()->id();
                $return->approved_at = now();
                $return->save();
            }

            DB::commit();

            return back()->with('success', 'Return approved successfully!');

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Return approval failed: '.$e->getMessage());

            return back()->with('error', 'Failed to approve return: '.$e->getMessage());
        }
    }

    /**
     * Process the physical and financial transactions for a return
     */
    private function _processApproval($saleReturn)
    {
        $data = is_string($saleReturn->refund_details) ? json_decode($saleReturn->refund_details, true) : $saleReturn->refund_details;

        if (! $data) {
            throw new \Exception('Invalid return data for processing');
        }

        $warehouseId = $data['warehouse_id'] ?? 1; // Default to 1 if missing
        $items = $data['items'] ?? [];
        $payments = $data['payments'] ?? [];
        $srMovements = [];

        // 1. Update Stock & Original Sale Items
        $sale = Sale::find($saleReturn->sale_id);

        foreach ($items as $item) {
            $productId = $item['product_id'];
            $qty = (float) $item['qty'];

            if ($qty <= 0) {
                continue;
            }

            // Update Warehouse Stock — UOM-aware credit for Sale Return
            $uomId      = $item['uom_id'] ?? null;
            $branchId   = \App\Models\Warehouse::where('id', $warehouseId)->value('branch_id') ?? 1;
            StockService::credit($productId, $uomId, $warehouseId, $branchId, $qty);

            // Prepare Stock Movement
            $srMovements[] = [
                'product_id' => $productId,
                'type' => 'in',
                'qty' => $qty,
                'ref_type' => 'SR',
                'ref_id' => $saleReturn->id,
                'note' => 'Sale return approved',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            // Update Sales Item (Decrement sold quantity)
            if ($sale && $sale->items) {
                $saleItem = $sale->items->where('product_id', $productId)->first();
                if ($saleItem) {
                    $saleItem->total_pieces = max(0, $saleItem->total_pieces - $qty);
                    $prod = \App\Models\Product::find($productId);
                    $ppb = ($prod && $prod->pieces_per_box > 0) ? (int)$prod->pieces_per_box : 1;
                    
                    $boxes = intdiv((int)$saleItem->total_pieces, $ppb);
                    $remPieces = (int)$saleItem->total_pieces % $ppb;
                    
                    $saleItem->qty = (float)($boxes . '.' . $remPieces);
                    $saleItem->loose_pieces = $remPieces;
                    $saleItem->save();
                }
            }
        }

        // Inert Stock Movements
        if (! empty($srMovements)) {
            DB::table('stock_movements')->insert($srMovements);
        }

        // 2. Journal Entries
        $customer = Customer::find($data['customer_id'] ?? $saleReturn->customer);
        $returnAmount = (float) $saleReturn->total_net;
        $date = now()->format('Y-m-d');
        $journalService = app(\App\Services\JournalEntryService::class);
        $balanceService = app(\App\Services\BalanceService::class);

        // Accounts
        $arAccountId = $balanceService->getAccountsReceivableId();
        $salesAccountId = $balanceService->getSalesRevenueId();

        if ($returnAmount > 0) {
            // Debit Sales Return (or Sales Revenue)
            $journalService->recordEntry(
                $saleReturn,
                $salesAccountId,
                $returnAmount,
                0,
                "Sale Return #{$saleReturn->id} - Invoice #{$sale->invoice_no}",
                $date
            );

            // Credit Customer (AR)
            $journalService->recordEntry(
                $saleReturn,
                $arAccountId,
                0,
                $returnAmount,
                "Sale Return #{$saleReturn->id} - Invoice #{$sale->invoice_no}",
                $date,
                $customer
            );
        }

        // 3. Process Payments (Refunds)
        $totalPaid = 0;
        foreach ($payments as $payment) {
            $amount = (float) ($payment['amount'] ?? 0);
            $accountId = $payment['account_id'];

            if ($amount <= 0 || ! $accountId) {
                continue;
            }

            $totalPaid += $amount;

            // Credit Cash/Bank (Money Out)
            $journalService->recordEntry(
                $saleReturn,
                $accountId,
                0,
                $amount,
                "Refund Payment for Sale Return #{$saleReturn->id}",
                $date
            );
        }

        // Debit Customer (AR) for the refund amount (since we paid them back)
        // Logic: Return credited AR (balance down). Refund debits AR (balance up/neutralized).
        // Net result: Sales reversed, Cash paid out. Customer balance neutral.
        if ($totalPaid > 0) {
            $journalService->recordEntry(
                $saleReturn,
                $arAccountId,
                $totalPaid,
                0,
                "Refund Payment for Sale Return #{$saleReturn->id}",
                $date,
                $customer
            );

            // Create Payment Voucher Record
            \App\Models\CustomerPayment::create([
                'customer_id' => $customer->id,
                'admin_or_user_id' => auth()->id(),
                'voucher_no' => 'SR-'.$saleReturn->id,
                'payment_date' => $date,
                'payment_method' => 'Cash',
                'amount' => $totalPaid,
                'note' => "Refund for Sale Return #{$saleReturn->id}",
                'type' => 'refund',
            ]);

            // Auto-Generate Payment Voucher (PV) for Refund
            try {
                $pvid = \App\Models\PaymentVoucher::generateInvoiceNo();
                // Extract accounts and amounts
                $pvAccounts = [];
                $pvAmounts = [];
                foreach ($payments as $p) {
                    if (($p['amount'] ?? 0) > 0) {
                        $pvAccounts[] = $p['account_id'];
                        $pvAmounts[] = $p['amount'];
                    }
                }

                \App\Models\PaymentVoucher::create([
                    'pvid' => $pvid,
                    'party_id' => json_encode([$customer->id]),
                    'type' => json_encode(['customer']),
                    'total_amount' => $totalPaid,
                    'receipt_date' => $date,
                    'entry_date' => $date,
                    'row_account_id' => json_encode($pvAccounts),
                    'row_account_head' => json_encode([]),
                    'amount' => json_encode($pvAmounts),
                    'remarks' => "Refund for Sale Return #{$saleReturn->id}",
                ]);
            } catch (\Exception $e) {
                \Log::error('Refund PV Creation Failed: '.$e->getMessage());
            }
        }

        // 4. Update Status
        $saleReturn->return_status = 'approved';
        $saleReturn->approved_by = auth()->id();
        $saleReturn->approved_at = now();
        $saleReturn->save();
    }

    /**
     * Reject a sale return
     */
    public function rejectReturn(Request $request, $id)
    {
        $request->validate([
            'rejection_reason' => 'required|string|min:10',
        ]);

        try {
            $return = SaleReturn::findOrFail($id);

            // Check if already processed
            if ($return->return_status !== 'pending') {
                return back()->with('error', 'This return has already been processed.');
            }

            // Update return status
            $return->return_status = 'rejected';
            $return->approved_by = auth()->id();
            $return->approved_at = now();
            $return->rejection_reason = $request->rejection_reason;
            $return->save();

            return back()->with('success', 'Return rejected successfully!');

        } catch (\Exception $e) {
            \Log::error('Return rejection failed: '.$e->getMessage());

            return back()->with('error', 'Failed to reject return: '.$e->getMessage());
        }
    }

    /**
     * Show detailed sale return information
     */
    public function saleReturnDetail($id)
    {
        $saleReturn = SaleReturn::with('customer_relation')->findOrFail($id);
        $sale = Sale::with(['customer_relation', 'items.product'])->findOrFail($saleReturn->sale_id);

        // Parse return items
        $returnItems = [];
        $productNames = explode(',', $saleReturn->product);
        $productCodes = explode(',', $saleReturn->product_code);
        $brands = explode(',', $saleReturn->brand);
        $units = explode(',', $saleReturn->unit);
        $prices = explode(',', $saleReturn->per_price);
        $discounts = explode(',', $saleReturn->per_discount);
        $quantities = explode(',', $saleReturn->qty);
        $totals = explode(',', $saleReturn->per_total);

        for ($i = 0; $i < count($productNames); $i++) {
            $returnItems[] = [
                'product_name' => $productNames[$i] ?? '',
                'product_code' => $productCodes[$i] ?? '',
                'brand' => $brands[$i] ?? '',
                'unit' => $units[$i] ?? '',
                'price' => $prices[$i] ?? 0,
                'discount' => $discounts[$i] ?? 0,
                'quantity' => $quantities[$i] ?? 0,
                'total' => $totals[$i] ?? 0,
            ];
        }

        // Get payment details
        $payments = \App\Models\CustomerPayment::where('note', 'like', "%Sale Return #{$saleReturn->id}%")->get();

        // Get journal entries
        $journalEntries = \App\Models\JournalEntry::where('source_type', 'App\Models\SaleReturn')
            ->where('source_id', $saleReturn->id)
            ->with('account')
            ->get();

        // Get approver and inspector info
        $approver = $saleReturn->approved_by ? \App\Models\User::find($saleReturn->approved_by) : null;
        $inspector = $saleReturn->inspected_by ? \App\Models\User::find($saleReturn->inspected_by) : null;

        return view('admin_panel.sale.return.detail', compact(
            'saleReturn',
            'sale',
            'returnItems',
            'payments',
            'journalEntries',
            'approver',
            'inspector'
        ));
    }

    public function saleinvoice($id)
    {
        $sale = Sale::with(['customer_relation.salesOfficer', 'items.batches', 'items.product.unit', 'items.product.brand'])->findOrFail($id);
        $this->syncAndResolveSaleItemBatches($sale);
        $items = $this->_getSaleItems($sale);

        // ─── BF Balance: Invoice create hone se pehle ka complete ledger balance ───
        $previousBalance = 0;
        $currentBalance  = 0;

        $customer   = $sale->customer_relation;
        $customerId = $sale->customer_id;

        if ($customerId && $customer) {

            // 1. Find the CustomerLedger entry that belongs to THIS sale
            //    (the row inserted by legacyLedgerInvoice when sale was posted)
            $thisSaleLedgerEntry = \App\Models\CustomerLedger::where('customer_id', $customerId)
                ->where('source_type', \App\Models\Sale::class)
                ->where('source_id', $sale->id)
                ->orderBy('id', 'asc')
                ->first();

            if ($thisSaleLedgerEntry) {
                // previous_balance on that row = balance before this sale was posted
                $previousBalance = (float) $thisSaleLedgerEntry->previous_balance;
            } else {
                // 2. Fallback: closing_balance of last CustomerLedger entry
                //    whose id is LESS than any entry created at/after this sale
                $minIdAtSale = \App\Models\CustomerLedger::where('customer_id', $customerId)
                    ->where('created_at', '>=', $sale->created_at)
                    ->min('id');

                $lastEntryBeforeSale = \App\Models\CustomerLedger::where('customer_id', $customerId)
                    ->when($minIdAtSale, fn($q) => $q->where('id', '<', $minIdAtSale))
                    ->orderBy('id', 'desc')
                    ->first();

                if ($lastEntryBeforeSale) {
                    $previousBalance = (float) $lastEntryBeforeSale->closing_balance;
                } else {
                    // 3. No prior ledger entries — use customer opening balance
                    $previousBalance = (float) ($customer->opening_balance ?? 0);
                }
            }

            $currentBalance = $previousBalance + (float) $sale->total_net;
        }

        return view('admin_panel.sale.saleinvoice', [
            'sale'            => $sale,
            'saleItems'       => $items,
            'previousBalance' => $previousBalance,
            'currentBalance'  => $currentBalance,
        ]);
    }

    public function saleedit($id)
    {
        // 1. Fetch Sale with all relations needed for accurate edit pre-population
        $sale = Sale::with([
            'items.batches',
            'items.uom',
            'items.product.packings',
            'items.product.unit',
            'items.product.warehouseStocks',
            'customer_relation',
            'employee',
            'branch',
            'payments.account',
            'deliveryNotes.items',
        ])->findOrFail($id);

        // Heal/resolve any DC-to-SaleItem 1-to-1 batch links before rendering Edit form
        $this->syncAndResolveSaleItemBatches($sale);
        $sale->load([
            'items.batches',
            'items.uom',
            'items.product.packings',
            'items.product.unit',
            'deliveryNotes.items',
        ]);

        $branchId = $this->getBranchId() ?? $sale->branch_id;

        // 2. Data for Dropdowns
        $customer = Customer::when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
        $warehouse = Warehouse::when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
        $accounts = app(\App\Services\BalanceService::class)->getPaymentAccounts();
        
        $employees = \App\Models\Hr\Employee::active()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereHas('designation', function ($q) {
                $q->where('is_sale_officer', 1);
            })
            ->orderBy('first_name')
            ->get();

        // 3. Build per-item batch & DC link metadata and available batches per product
        $itemMeta = [];
        $productIds = $sale->items->pluck('product_id')->filter()->unique()->values()->all();
        $selectedBatchIds = [];

        $activeDcItemsBySaleItem = \App\Models\DeliveryNoteItem::whereHas('dcNote', function ($q) use ($sale) {
                $q->where('sale_id', $sale->id)->where('status', '!=', 'cancelled');
            })
            ->whereNotNull('sale_item_id')
            ->orderBy('id', 'asc')
            ->get()
            ->groupBy('sale_item_id');

        $isSoEditMode = ($sale->mode === 'so' || in_array($sale->sale_status, ['draft', 'in_delivery', 'delivered', 'booked']));
        $directBatchBySaleItem = $sale->items->isEmpty()
            ? collect()
            : DB::table('sale_item_batches')
                ->whereIn('sale_item_id', $sale->items->pluck('id'))
                ->whereNull('delivery_note_item_id')
                ->orderBy('id', 'asc')
                ->get()
                ->groupBy('sale_item_id');

        foreach ($sale->items as $item) {
            $linkedDcis = $activeDcItemsBySaleItem->get($item->id, collect());
            if ($isSoEditMode) {
                $directSib = $directBatchBySaleItem->get($item->id, collect())->first();
                $firstBatch = ($directSib && $directSib->product_batch_id)
                    ? ($item->batches->firstWhere('id', $directSib->product_batch_id) ?? \App\Models\ProductBatch::find($directSib->product_batch_id))
                    : null;
                $firstDci = null;
            } else {
                $firstBatch = $item->batches->first();
                $firstDci = $linkedDcis->first();

                if (!$firstBatch && $firstDci && $firstDci->batch_id) {
                    $firstBatch = \App\Models\ProductBatch::find($firstDci->batch_id);
                }
            }

            $resolvedBatchId = $firstBatch->id ?? ($firstDci->batch_id ?? null);
            $rawLot = $firstBatch->batch_number ?? ($firstDci->lot_number ?? '');
            $isNoBatch = in_array(strtoupper(trim((string) $rawLot)), ['NO-BATCH', 'NO BATCH', 'DEFAULT', 'N/A', 'NONE', '-', '']);
            $resolvedLot = $isNoBatch ? '' : $rawLot;

            $rawExpObj = ($firstBatch && $firstBatch->exp_date)
                ? $firstBatch->exp_date
                : (($firstDci && $firstDci->exp_date) ? \Carbon\Carbon::parse($firstDci->exp_date) : null);
            $isNoExp = !$rawExpObj || $rawExpObj->year >= 2090;
            $resolvedExp = $isNoExp ? '' : $rawExpObj->format('Y-m-d');

            if ($resolvedBatchId) {
                $selectedBatchIds[] = (int) $resolvedBatchId;
            }

            $itemMeta[$item->id] = [
                'batch_id'   => $resolvedBatchId,
                'lot_number' => $resolvedLot,
                'exp_date'   => $resolvedExp,
                'dc_item_ids'=> $linkedDcis->pluck('id')->implode(','),
                'is_dc_item' => $linkedDcis->isNotEmpty(),
            ];
        }

        // Preload available batches + any currently assigned (even if consumed) batches per product
        $allBatchesForSaleProducts = empty($productIds)
            ? collect()
            : \App\Models\ProductBatch::with('product')
                ->whereIn('product_id', $productIds)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->where(function ($q) use ($selectedBatchIds) {
                    $q->available();
                    if (!empty($selectedBatchIds)) {
                        $q->orWhereIn('id', array_unique($selectedBatchIds));
                    }
                })
                ->orderByRaw('CASE WHEN exp_date IS NULL THEN 1 ELSE 0 END, exp_date ASC, id ASC')
                ->get()
                ->groupBy('product_id');

        $productBatchesMap = [];
        foreach ($allBatchesForSaleProducts as $pid => $bList) {
            $productBatchesMap[$pid] = $bList->map(function ($b) {
                $mode = $b->product->size_mode ?? 'standard';
                $ppb = ($b->product && $b->product->pieces_per_box > 0) ? (int) $b->product->pieces_per_box : 1;
                $piecesFloat = (float) $b->qty_remaining;
                if ($mode === 'by_cartons' || $mode === 'by_carton') {
                    $boxes = floor($piecesFloat / $ppb);
                    $rem = round($piecesFloat - ($boxes * $ppb));
                    $qtyStr = $rem > 0 ? "{$boxes}box+{$rem}piece" : "{$boxes}box";
                } else {
                    $qtyStr = rtrim(rtrim((string) $piecesFloat, '0'), '.');
                    if ($qtyStr === '') $qtyStr = '0';
                }

                $isNoExp = !$b->exp_date || $b->exp_date->year >= 2090;
                $expDisp = $isNoExp ? '' : $b->exp_date->format('M Y');
                $isNoBatch = in_array(strtoupper(trim((string) $b->batch_number)), ['NO-BATCH', 'NO BATCH', 'DEFAULT', 'N/A', 'NONE', '']);

                $labelParts = [];
                if (!$isNoBatch) $labelParts[] = "Batch {$b->batch_number}";
                if (!$isNoExp) $labelParts[] = "EXP: {$expDisp}";
                $labelParts[] = "Qty: {$qtyStr}";

                return [
                    'id'           => $b->id,
                    'label'        => implode(' | ', $labelParts),
                    'batch_number' => $isNoBatch ? '' : $b->batch_number,
                    'exp_date'     => (!$isNoExp && $b->exp_date) ? $b->exp_date->format('Y-m-d') : '',
                    'qty_remaining'=> (float) $b->qty_remaining,
                    'warehouse_id' => $b->warehouse_id,
                ];
            })->values()->all();
        }

        // 4. For Import Modals (SO and DC)
        $sales = Sale::with(['customer_relation', 'items.product'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        $dcNotes = \App\Models\DeliveryNote::with(['sale', 'customer', 'items.product', 'items.saleItem'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest()
            ->get();

        $nextInvoiceNumber = $sale->invoice_no;

        // 5. Return the Edit Sale View
        return view('admin_panel.sale.edit_sale', compact(
            'warehouse',
            'customer',
            'nextInvoiceNumber',
            'accounts',
            'sale',
            'employees',
            'sales',
            'dcNotes',
            'itemMeta',
            'productBatchesMap'
        ));
    }

    public function updatesale(Request $request, $id)
    {
        $sale = Sale::findOrFail($id);
        if (in_array($sale->sale_status, ['posted', 'cancelled', 'returned'])) {
            return redirect()->back()->with('error', 'Cannot edit a '.$sale->sale_status.' sale.');
        }

        return $this->processSale($request, $sale);
    }

    public function saledc($id)
    {
        $sale = Sale::with(['customer_relation', 'items.batches', 'items.product.unit', 'items.product.brand'])->findOrFail($id);
        $this->syncAndResolveSaleItemBatches($sale);
        $items = $this->_getSaleItems($sale);

        return view('admin_panel.sale.saledc', ['sale' => $sale, 'saleItems' => $items]);
    }

    public function salereceipt($id)
    {
        $sale = Sale::with(['customer_relation', 'items.batches', 'items.product.unit', 'items.product.brand'])->findOrFail($id);
        $this->syncAndResolveSaleItemBatches($sale);
        $items = $this->_getSaleItems($sale);

        // Logic for Previous Balance (copied from saleinvoice)
        $journalEntry = \App\Models\JournalEntry::where('source_type', \App\Models\Sale::class)
            ->where('source_id', $sale->id)
            ->where('debit', '>', 0) // The debit to customer
            ->first();

        $previousBalance = 0;
        $currentBalance = 0;

        if ($journalEntry && $sale->customer_id) {
            // Calculate Previous Balance: Sum of (Dr - Cr) for all entries BEFORE this one
            $previousBalance = \App\Models\JournalEntry::where('party_type', \App\Models\Customer::class)
                ->where('party_id', $sale->customer_id)
                ->where('id', '<', $journalEntry->id)
                ->sum(\Illuminate\Support\Facades\DB::raw('debit - credit'));

            // Current Balance
            $currentBalance = $previousBalance + $sale->total_net;
        } else {
            // Fallback if no journal entry (legacy or draft)
            $customer = $sale->customer_relation;
            if ($customer) {
                // Try to get balance from ledger or master (simplified fallback)
                $previousBalance = $customer->previous_balance ?? 0;
            }
            $currentBalance = $previousBalance + $sale->total_net;
        }

        return view('admin_panel.sale.salereceipt', [
            'sale' => $sale,
            'saleItems' => $items,
            'previousBalance' => $previousBalance,
            'currentBalance' => $currentBalance,
        ]);
    }

    public function postFinal(Request $request)
    {
        // If the request contains full form data, we process it as an update + post
        // If it only contains an ID, we just transition state?
        // Based on previous code, it receives form data.
        $request->merge(['action' => 'post']);

        $id = $request->booking_id ?? $request->draft_id;
        if ($id) {
            $sale = Sale::findOrFail($id);
            if ($sale->sale_status === 'post') {
                return response()->json(['ok' => true, 'msg' => 'Already Posted', 'invoice_url' => route('sales.invoice', $sale->id)]);
            }

            return $this->processSale($request, $sale);
        }

        return $this->processSale($request, new Sale);
    }

    public function unpost($id)
    {
        try {
            DB::beginTransaction();
            $sale = Sale::with('items')->findOrFail($id);

            if ($sale->sale_status !== 'post') {
                return redirect()->back()->with('error', 'Only posted SRNs can be un-posted.');
            }

            // check permissions
            if (!auth()->user()->can('sales.unpost') && !auth()->user()->isSuperAdmin()) {
                return redirect()->back()->with('error', 'You do not have permission to un-post.');
            }

            // Ensure DC-item and batch links are properly aligned before reversing direct stock
            $this->syncAndResolveSaleItemBatches($sale);
            $sale->unsetRelation('items');
            $sale->load('items.product');

            // 2. Reverse Accounting (Vouchers, Ledger, Payments)
            $transactionService = app(\App\Services\TransactionService::class);
            $transactionService->reverseSaleAccounting($sale);

            // Revert Stock & Batches for Direct Sale items (or direct portion of hybrid DC+Direct SIN)
            // DC-covered quantities and DC-owned batch deductions (delivery_note_item_id IS NOT NULL) remain with the active DC.
            $isDirectSale = in_array(strtolower($sale->mode ?? 'sin'), ['sin', 'srn']);
            if ($isDirectSale) {
                $this->handleStockImpact($sale, 'in');

                // Revert only direct SIN batch deductions (leave DC batch deductions untouched)
                foreach ($sale->items as $item) {
                    $batchDeductions = DB::table('sale_item_batches')
                        ->where('sale_item_id', $item->id)
                        ->whereNull('delivery_note_item_id')
                        ->get();
                    foreach ($batchDeductions as $bd) {
                        $batch = \App\Models\ProductBatch::where('id', $bd->product_batch_id)->lockForUpdate()->first();
                        if ($batch) {
                            $batch->qty_remaining += $bd->qty_deducted;
                            if ($batch->qty_remaining > 0 && $batch->status === 'consumed') {
                                $batch->status = ($batch->exp_date && \Carbon\Carbon::parse($batch->exp_date)->lt(now())) ? 'expired' : 'active';
                            }
                            $batch->save();
                        }
                    }

                    DB::table('sale_item_batches')
                        ->where('sale_item_id', $item->id)
                        ->whereNull('delivery_note_item_id')
                        ->delete();
                }
            }

            // 3. Update Status
            $sale->update(['sale_status' => 'un-post', 'mode' => 'sin']);

            DB::commit();
            
            if (request()->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'SRN un-posted successfully and reverted to draft.'
                ]);
            }

            return redirect()->back()->with('success', 'SRN un-posted successfully and reverted to draft.');

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("SRN Un-post Error: " . $e->getMessage());

            if (request()->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error: ' . $e->getMessage()
                ], 500);
            }

            return redirect()->back()->with('error', 'Error: ' . $e->getMessage());
        }
    }

    public function destroy($id)
    {
        try {
            $sale = Sale::with('items')->findOrFail($id);
            
            // Check if any item has been delivered
            $deliveredSum = $sale->items->sum('delivered_qty');
            if ($deliveredSum > 0) {
                return response()->json([
                    'ok' => false,
                    'msg' => 'Cannot delete sale order. Delivery has already been processed for some or all items.'
                ], 422);
            }

            DB::transaction(function() use ($sale) {
                // Delete items
                $sale->items()->delete();
                // Delete sale
                $sale->delete();
            });

            return response()->json([
                'ok' => true,
                'msg' => 'Sale Order deleted successfully.'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'msg' => 'Failed to delete: ' . $e->getMessage()
            ], 500);
        }
    }

    private function processSale(Request $request, Sale $sale)
    {
        // 0. Ensure a specific branch is selected
        $branchId = $this->getBranchId() ?? ($sale->exists ? $sale->branch_id : null) ?? $request->input('branch_id');

        if (! $branchId) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please select a specific branch before creating or saving a sale invoice. Operations under "All Branches" are not permitted.',
                ], 422);
            }

            return redirect()->back()->with('error', 'Please select a specific branch before creating or saving a sale invoice. Operations under "All Branches" are not permitted.')->withInput();
        }

        // 1. Validation
        $request->validate([
            'customer' => 'required|exists:customers,id',
            'product_id' => 'required|array|min:1',
            'product_id.*' => 'required|exists:products,id',
            'qty' => 'required|array|min:1',
            'warehouse_id' => 'required|array',
        ]);

        // No longer preventing duplicate products as per user request to allow different UOMs/batches etc. in same sale.
        // if (count($request->product_id) !== count(array_unique($request->product_id))) {
        //     throw \Illuminate\Validation\ValidationException::withMessages(['product_id' => 'Duplicate products are not allowed in a single sale. Please merge quantities.']);
        // }

        $incomingMode = strtolower($request->mode ?? 'sin');
        $normalizedMode = ($incomingMode === 'so') ? 'so' : 'sin';
        $request->merge(['mode' => $normalizedMode]);

        if ($normalizedMode == 'so') {
            $status = 'draft';
        } else {
            $status = $request->action === 'post' ? 'post' : 'un-post';
        }

        // Concurrency Safe Transaction
        return DB::transaction(function () use ($request, $sale, $status, $branchId, $normalizedMode) {

            // 2. Prepare Header Data
            $isNew = ! $sale->exists;
            $wasPosted = ($sale->sale_status === 'post');
            $wasDirectSale = in_array(strtolower($sale->mode ?? 'sin'), ['sin', 'srn'])
                && !in_array($sale->sale_status, ['draft', 'in_delivery', 'delivered', 'booked'], true);

            // If updating an existing SIN/SRN, align its previous DC-item & batch links BEFORE mutating mode/status
            if (! $isNew && $wasDirectSale) {
                $this->syncAndResolveSaleItemBatches($sale);
            }
            $parseDateSafe = function ($val) {
                if (! $val) return null;
                try {
                    return \Carbon\Carbon::parse(str_replace('/', '-', $val))->format('Y-m-d');
                } catch (\Exception $e) {
                    return null;
                }
            };

            $sale->customer_id           = $request->customer;
            $sale->employee_id           = $request->sales_officer_id;
            $sale->commission_percentage = $request->filled('commission_percentage') ? floatval($request->commission_percentage) : null;
            $sale->reference             = $request->reference;
            $sale->sale_date             = $parseDateSafe($request->purchase_date) ?? ($sale->sale_date ?: now()->format('Y-m-d'));
            $sale->vendor_bill_no        = $request->vendor_bill_no;
            if ($request->has('dc_date')) {
                $sale->dc_date = $parseDateSafe($request->dc_date);
            }
            $sale->order_no              = $request->order_no;
            $sale->sale_order_no         = $request->sale_order_no;
            if ($request->has('so_date')) {
                $sale->so_date = $parseDateSafe($request->so_date);
            }
            
            if ($request->filled('total_amount_Words')) {
                $sale->total_amount_Words = $request->total_amount_Words;
            }
            $sale->sale_status = $status;
            $sale->is_gst_invoice = $request->boolean('is_gst_invoice');
            $sale->enable_hs_code = $request->enable_hs_code ? 1 : 0;
            $sale->branch_id   = (int) $branchId;
            $sale->mode        = $normalizedMode;
            if ($isNew) {
                $sale->created_by = auth()->id() ?? 1;
            }

            // Credit Days & Due Date (Optional — preserve on edit if field omitted)
            if ($request->has('credit_days')) {
                if ($request->filled('credit_days') && $request->credit_days > 0) {
                    $creditDays = (int) $request->credit_days;
                    $sale->credit_days = $creditDays;
                    $baseDate = $sale->sale_date ? \Carbon\Carbon::parse($sale->sale_date) : now();
                    $sale->due_date = $baseDate->addDays($creditDays);
                } else {
                    $sale->credit_days = null;
                    $sale->due_date = null;
                }
            } elseif ($sale->credit_days > 0 && $sale->sale_date) {
                $sale->due_date = \Carbon\Carbon::parse($sale->sale_date)->addDays((int) $sale->credit_days);
            }

            // ONLY generate or set invoice number if it doesn't already have one,
            // OR if converting an existing draft Sale Order (SO-*) into a Sale Invoice Note (mode == 'sin')
            $isConvertingSoToSin = ($normalizedMode == 'sin' && $sale->invoice_no && str_starts_with($sale->invoice_no, 'SO-'));

            if (!$sale->invoice_no || $isConvertingSoToSin) {
                if ($isConvertingSoToSin && !$sale->sale_order_no) {
                    $sale->sale_order_no = $sale->invoice_no;
                }

                // Check if user provided manual invoice number
                if ($request->filled('invoice_no') && !str_starts_with(trim($request->invoice_no), 'SO-')) {
                    $manualInvoice = trim($request->invoice_no);

                    // Check for duplicates
                    $exists = Sale::where('invoice_no', $manualInvoice)
                        ->when($sale->id, fn($q) => $q->where('id', '!=', $sale->id))
                        ->exists();
                    if ($exists) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'invoice_no' => "Invoice number '{$manualInvoice}' already exists. Please use a different number or leave blank for auto-generation.",
                        ]);
                    }

                    $sale->invoice_no = $manualInvoice;
                } else {
                    // Auto-generate unique invoice number
                    $prefix = $normalizedMode == 'so' ? 'SO-' : 'SIN-';
                    $sale->invoice_no = $this->generateUniqueInvoiceNo($prefix);
                }
            }

            // We will calculate totals from verified items
            $total_bill = 0;
            $total_gst = 0;
            $total_inc_tax = 0;
            $total_adv_tax = 0;
            $total_items = 0;

            $sale->save(); // Save first to get ID

            // 3. Process Items
            $dcIds = array_values(array_filter(array_map('intval', explode(',', (string) $request->input('dc_ids', '')))));
            if ($request->filled('dc_id') && !in_array((int) $request->dc_id, $dcIds)) {
                $dcIds[] = (int) $request->dc_id;
            }
            $hasDcOnSale = !empty($dcIds) || ($sale->id && \App\Models\DeliveryNote::where('sale_id', $sale->id)->where('status', '!=', 'cancelled')->exists());

            // Delete old items if updating
            if (! $isNew) {
                $sale->unsetRelation('items');
                $sale->load('items.product');

                if ($wasPosted) {
                    // Reverse previous accounting entries to prevent duplicate ledger/journal rows if edited while posted
                    app(\App\Services\TransactionService::class)->reverseSaleAccounting($sale);

                    // Restore warehouse & batch stocks ONLY for direct SIN items/portions (DC manages its own stock)
                    if ($wasDirectSale) {
                        $this->handleStockImpact($sale, 'in');

                        foreach ($sale->items as $item) {
                            $deductions = DB::table('sale_item_batches')
                                ->where('sale_item_id', $item->id)
                                ->whereNull('delivery_note_item_id')
                                ->get();
                            foreach ($deductions as $d) {
                                $batch = \App\Models\ProductBatch::where('id', $d->product_batch_id)->lockForUpdate()->first();
                                if ($batch) {
                                    $batch->qty_remaining += $d->qty_deducted;
                                    if ($batch->qty_remaining > 0 && $batch->status === 'consumed') {
                                        $batch->status = ($batch->exp_date && \Carbon\Carbon::parse($batch->exp_date)->lt(now())) ? 'expired' : 'active';
                                    }
                                    $batch->save();
                                }
                            }
                        }
                    }
                }

                // Delete ONLY direct-sale batch rows; unlink (never delete!) DC-owned batch rows
                foreach ($sale->items as $item) {
                    DB::table('sale_item_batches')
                        ->where('sale_item_id', $item->id)
                        ->whereNull('delivery_note_item_id')
                        ->delete();

                    DB::table('sale_item_batches')
                        ->where('sale_item_id', $item->id)
                        ->whereNotNull('delivery_note_item_id')
                        ->update(['sale_item_id' => null]);
                }

                // Temporarily unlink DC items on this sale so recreated SaleItems can claim them 1-to-1
                \App\Models\DeliveryNoteItem::whereHas('dcNote', function ($q) use ($sale) {
                    $q->where('sale_id', $sale->id)->where('status', '!=', 'cancelled');
                })->update(['sale_item_id' => null]);

                SaleItem::where('sale_id', $sale->id)->delete();
                $sale->unsetRelation('items');
            }

            if (!empty($dcIds)) {
                \App\Models\DeliveryNoteItem::whereIn('dc_note_id', $dcIds)->update(['sale_item_id' => null]);
                DB::table('sale_item_batches')
                    ->whereIn('delivery_note_item_id', function ($q) use ($dcIds) {
                        $q->select('id')->from('delivery_note_items')->whereIn('dc_note_id', $dcIds);
                    })
                    ->update(['sale_item_id' => null]);
            }

            \Log::info('Processing Sale: ' . json_encode($request->only(['action', 'mode', 'customer', 'product_id', 'qty', 'loose_pieces'])));
            $productIds = $request->product_id;
            $quantities = $request->qty;
            $warehouses = $request->warehouse_id;
            $discounts = $request->item_disc ?? [];
            $packingNames = $request->pieces_per_box ?? []; 
            $uomFactors  = $request->item_uom_factor ?? [];

            foreach ($productIds as $index => $pid) {
                if (! $pid) {
                    \Log::info("Skip index $index: No product ID");
                    continue;
                }

                $qtyInput = (float) ($quantities[$index] ?? 0);
                $looseInput = (float) ($request->loose_pieces[$index] ?? 0);
                \Log::info("Item index $index: PID=$pid, Qty=$qtyInput, Loose=$looseInput");
                if ($qtyInput <= 0 && $looseInput <= 0) {
                    \Log::info("Skip index $index: zero qty");
                    continue;
                }

                $product = Product::findOrFail($pid);
                $uomName = $packingNames[$index] ?? 'Piece';
                $uomFactor = (float) ($uomFactors[$index] ?? 1);

                // Use SIN- for Sale Invoice Note and SO- for Sale Order
                // fall back to price_per_piece[] for legacy forms, then to DB sale price.
                $inputPrice = (float) ($request->price[$index] ?? $request->price_per_piece[$index] ?? 0);
                $oldMasterSalePrice = (float) $product->sale_price_per_piece;

                $dbPrice = $inputPrice > 0 ? $inputPrice : ($oldMasterSalePrice > 0 ? $oldMasterSalePrice : 0);

                // Update Master Price and Log if changed
                if ($inputPrice > 0 && $inputPrice != $oldMasterSalePrice) {
                    $product->update(['sale_price_per_piece' => $inputPrice]);
                    PriceLog::log($pid, 'sale', $oldMasterSalePrice, $inputPrice, 'SRN', $sale->invoice_no, "Sale price updated via SRN #{$sale->invoice_no}");
                }

                \Log::info("SaleItem #{$index}: Product {$product->item_name}, InputPrice: {$inputPrice}, FinalPrice: {$dbPrice}");

                $uomIdRaw = $request->uom_id[$index] ?? null;
                $isNewUom = ($uomIdRaw === 'NEW' || ($request->is_new_uom[$index] ?? '0') === '1');

                if ($isNewUom) {
                    $uomName = $request->uom_name[$index] ?? ($uomFactor > 1 ? '1x' . (int) $uomFactor : 'Piece');
                    $uom = \App\Models\ProductUom::create([
                        'product_id' => $pid,
                        'name' => $uomName,
                        'pieces_per_box' => $uomFactor,
                        'sale_price' => $dbPrice * $uomFactor // Rough estimate
                    ]);
                    $resolvedUomId = $uom->id;
                } else {
                    $resolvedUomId = (is_numeric($uomIdRaw) && $uomIdRaw > 0) ? (int) $uomIdRaw : null;
                    if (!$resolvedUomId && isset($packingNames[$index]) && is_numeric($packingNames[$index]) && (int) $packingNames[$index] > 0) {
                        $resolvedUomId = (int) $packingNames[$index];
                    }
                    if ($resolvedUomId) {
                        $uomModel = \App\Models\ProductUom::find($resolvedUomId);
                        $uomName = $uomModel?->name ?: ($uomFactor > 1 ? '1x' . (int) $uomFactor : ($product->unit->name ?? 'Piece'));
                    } else {
                        $rawPkgName = trim((string) ($packingNames[$index] ?? ''));
                        $uomName = ($rawPkgName !== '' && !is_numeric($rawPkgName))
                            ? $rawPkgName
                            : ($uomFactor > 1 ? '1x' . (int) $uomFactor : ($product->unit->name ?? 'Piece'));
                    }
                }

                $ppb = (float) ($uomFactors[$index] ?? 1);
                
                // Paid Quantity
                $boxes = (float) ($request->qty[$index] ?? 0);
                $loose = (float) ($request->loose_pieces[$index] ?? 0);
                $totalPieces = ($boxes * $ppb) + $loose;
                $storedQtyBox = $boxes; // Store input boxes

                // Free Quantity (Now just total pieces in one field)
                $freeTotalPieces = (float) ($request->free_loose_pieces[$index] ?? 0);
                $storedFreeQty = $ppb > 0 ? (float)($freeTotalPieces / $ppb) : $freeTotalPieces;

                $discount = (float) ($discounts[$index] ?? 0);
                $discType = $request->item_disc_type[$index] ?? 'amount'; // 'amount' refers to total row discount (new default)
                $gstRate   = (float) ($request->gst[$index] ?? 0);
                $incTaxPct = (float) ($request->inc_tax[$index] ?? 0);  // Now treated as %
                $advTaxVal = (float) ($request->adv_tax[$index] ?? 0);
                $advTaxType = $request->adv_tax_type[$index] ?? 'percent';

                // Calculate Line Subtotal (after item discount)
                $subTotal = (float) ($totalPieces * $dbPrice);
                $calcDiscountAmount = 0;
                $calcDiscountPercent = 0;

                if ($discType === 'percent') {
                     $calcDiscountAmount = ($subTotal * $discount / 100);
                     $calcDiscountPercent = $discount;
                } else {
                     // Fixed Amount (now treated as TOTAL row discount)
                     $calcDiscountAmount = $discount;
                     $calcDiscountPercent = $subTotal > 0 ? ($discount / $subTotal) * 100 : 0;
                }
                
                $postDiscSub = max(0, $subTotal - $calcDiscountAmount);

                // Pakistan Standard line calculation:
                // GST is ADDED on post-disc subtotal
                $rowGstAmount = $postDiscSub * ($gstRate / 100);
                // Advance Tax is ADDED on the post-discount subtotal plus GST.
                $advTaxAmt    = AdvanceTaxCalculator::amount($postDiscSub, $rowGstAmount, $advTaxVal, $advTaxType);
                // Income Tax (WHT) is DEDUCTED on total after GST and Advance Tax
                $incTaxAmt    = ($postDiscSub + $rowGstAmount + $advTaxAmt) * ($incTaxPct / 100);
                // Line total stored: subtotal + GST + Adv - WHT
                $lineTotal    = $postDiscSub + $rowGstAmount + $advTaxAmt - $incTaxAmt;

                $fallbackWhId = $fallbackWhId ?? (\App\Models\Warehouse::where('branch_id', $sale->branch_id)->value('id') ?? \App\Models\Warehouse::value('id'));
                $candidateWhId = !empty($warehouses[$index]) ? (int) $warehouses[$index] : 0;
                $resolvedItemWhId = ($candidateWhId > 0 && \App\Models\Warehouse::where('id', $candidateWhId)->exists())
                    ? $candidateWhId
                    : $fallbackWhId;
                $saleItem = new SaleItem;
                $saleItem->sale_id = $sale->id;
                $saleItem->product_id = $pid;
                $saleItem->warehouse_id = $resolvedItemWhId;
                $saleItem->product_name = $product->item_name; // Store name snapshot

                $saleItem->qty = $storedQtyBox; // Store as Box equivalent for consistency
                $saleItem->total_pieces = $totalPieces;
                $saleItem->uom_id = $resolvedUomId;
                $saleItem->uom_name = $uomName;
                $saleItem->uom_factor = $uomFactor;
                $saleItem->loose_pieces = $loose;

                $saleItem->free_qty = $storedFreeQty;
                $saleItem->free_total_pieces = $freeTotalPieces;
                $saleItem->hs_code = $request->hs_code[$index] ?? $product->hs_code;

                $saleItem->price = $dbPrice;
                $saleItem->discount_percent = $calcDiscountPercent;
                $saleItem->discount_amount = $calcDiscountAmount;
                $saleItem->gst_percent = $gstRate;
                $saleItem->gst_amount  = $rowGstAmount;
                $saleItem->inc_tax     = $incTaxPct;   // store % for reference
                $saleItem->adv_tax     = $advTaxVal;   // store value for reference
                $saleItem->total = $lineTotal;

                // Meta
                $saleItem->brand_id = $product->brand_id;
                $saleItem->unit_id = $product->unit_id;
                $saleItem->size_mode = $product->size_mode;

                $saleItem->save();

                // Link Batches (Lot/Expiry tracking) and handle 1-to-1 DC linking + direct SIN deduction
                $batchId = !empty($request->batch_id[$index]) ? (int) $request->batch_id[$index] : null;
                $rawDcItemIds = array_values(array_filter(array_map('intval', explode(',', (string) ($request->dc_item_id[$index] ?? '')))));
                $hasExplicitDcInput = $request->has('dc_item_id');

                $matchedDcItems = collect();
                if ($hasDcOnSale || !empty($rawDcItemIds)) {
                    $unclaimedDcQuery = \App\Models\DeliveryNoteItem::where('product_id', $pid)
                        ->whereNull('sale_item_id')
                        ->where(function ($q) use ($dcIds, $sale) {
                            if (!empty($dcIds)) {
                                $q->whereIn('dc_note_id', $dcIds);
                            }
                            if ($sale->id) {
                                $q->orWhereHas('dcNote', function ($dq) use ($sale) {
                                    $dq->where('sale_id', $sale->id)->where('status', '!=', 'cancelled');
                                });
                            }
                        });

                    if (!empty($rawDcItemIds)) {
                        $matchedDcItems = (clone $unclaimedDcQuery)
                            ->whereIn('id', $rawDcItemIds)
                            ->orderBy('id', 'asc')
                            ->get();
                    } elseif ($normalizedMode === 'so' && !$hasExplicitDcInput) {
                        // On Sale Order edit without explicit dc_item_id[], re-attach all active partial DC items for this product
                        $matchedDcItems = (clone $unclaimedDcQuery)
                            ->orderBy('id', 'asc')
                            ->get();
                    } elseif (!$hasExplicitDcInput || !empty($dcIds)) {
                        // Fallback when importing DCs without explicit dc_item_id[] per row
                        $singleDci = null;
                        if ($batchId) {
                            $singleDci = (clone $unclaimedDcQuery)
                                ->where('batch_id', $batchId)
                                ->whereRaw('ABS(total_pieces - ?) < 0.01', [$totalPieces])
                                ->orderBy('id', 'asc')
                                ->first();
                        }
                        if (!$singleDci) {
                            $singleDci = (clone $unclaimedDcQuery)
                                ->whereRaw('ABS(total_pieces - ?) < 0.01', [$totalPieces])
                                ->orderBy('id', 'asc')
                                ->first();
                        }
                        if (!$singleDci && !empty($dcIds)) {
                            $singleDci = (clone $unclaimedDcQuery)
                                ->where('total_pieces', '<=', $totalPieces + 0.01)
                                ->orderBy('id', 'asc')
                                ->first();
                        }
                        if ($singleDci) {
                            $matchedDcItems = collect([$singleDci]);
                        }
                    }
                }

                $deliveredPiecesOnRow = 0.0;
                $canSwapDcBatch = ($normalizedMode !== 'so' && $matchedDcItems->count() === 1);
                foreach ($matchedDcItems as $dci) {
                    $dci->update(['sale_item_id' => $saleItem->id]);
                    $dciPieces = (float) $dci->total_pieces;
                    $deliveredPiecesOnRow += $dciPieces;

                    // If user explicitly changed the batch on a 1-to-1 DC-backed SIN row, swap the batch deduction cleanly
                    if ($canSwapDcBatch && $batchId && $dci->batch_id && $batchId !== (int) $dci->batch_id) {
                        $oldSibs = DB::table('sale_item_batches')->where('delivery_note_item_id', $dci->id)->get();
                        if ($oldSibs->isNotEmpty()) {
                            foreach ($oldSibs as $osib) {
                                \App\Http\Controllers\ProductBatchController::returnToBatch((int) $osib->product_batch_id, (float) $osib->qty_deducted);
                            }
                            DB::table('sale_item_batches')->where('delivery_note_item_id', $dci->id)->delete();
                        } else {
                            \App\Http\Controllers\ProductBatchController::returnToBatch((int) $dci->batch_id, $dciPieces);
                        }

                        $newDeductions = \App\Http\Controllers\ProductBatchController::deductFromBatches(
                            $pid,
                            $dciPieces,
                            (int) ($dci->warehouse_id ?: $saleItem->warehouse_id),
                            $batchId,
                            $sale->branch_id
                        );
                        $newBatchObj = \App\Models\ProductBatch::find($batchId);
                        if ($newBatchObj) {
                            $dci->update([
                                'batch_id'   => $newBatchObj->id,
                                'lot_number' => $newBatchObj->batch_number,
                                'mfg_date'   => $newBatchObj->mfg_date,
                                'exp_date'   => $newBatchObj->exp_date,
                            ]);
                        }
                        foreach ($newDeductions as $nd) {
                            DB::table('sale_item_batches')->insert([
                                'sale_item_id'          => $saleItem->id,
                                'delivery_note_item_id' => $dci->id,
                                'product_batch_id'      => $nd['batch_id'],
                                'qty_deducted'          => $nd['qty'],
                                'created_at'            => now(),
                                'updated_at'            => now(),
                            ]);
                        }
                    } else {
                        // Preserve the DC item's original batch link (restore if previously missing)
                        $updatedCount = DB::table('sale_item_batches')
                            ->where('delivery_note_item_id', $dci->id)
                            ->update(['sale_item_id' => $saleItem->id]);

                        if ($updatedCount === 0 && $dci->batch_id) {
                            DB::table('sale_item_batches')->insert([
                                'sale_item_id'          => $saleItem->id,
                                'delivery_note_item_id' => $dci->id,
                                'product_batch_id'      => $dci->batch_id,
                                'qty_deducted'          => $dciPieces,
                                'created_at'            => $dci->created_at ?? now(),
                                'updated_at'            => now(),
                            ]);
                        }
                    }
                }

                if ($deliveredPiecesOnRow > 0) {
                    if ($deliveredPiecesOnRow > (float) $totalPieces + 0.01) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'qty' => "Quantity for '{$product->item_name}' ({$totalPieces} pcs) cannot be reduced below already delivered quantity ({$deliveredPiecesOnRow} pcs).",
                        ]);
                    }
                    $saleItem->update(['delivered_qty' => min($totalPieces, $deliveredPiecesOnRow)]);
                }

                // Deduct or link any remaining direct (non-DC) pieces on this SaleItem
                $directPieces = max(0.0, (float) $totalPieces - $deliveredPiecesOnRow);
                if ($directPieces > 0.0001) {
                    if (in_array($normalizedMode, ['sin', 'srn']) && $status === 'post') {
                        $deductions = \App\Http\Controllers\ProductBatchController::deductFromBatches(
                            $pid,
                            $directPieces,
                            $saleItem->warehouse_id,
                            $batchId,
                            $sale->branch_id
                        );
                        if ($deliveredPiecesOnRow <= 0 && !empty($deductions[0]['warehouse_id'])) {
                            $saleItem->update(['warehouse_id' => $deductions[0]['warehouse_id']]);
                        }
                        foreach ($deductions as $d) {
                            DB::table('sale_item_batches')->insert([
                                'sale_item_id'          => $saleItem->id,
                                'delivery_note_item_id' => null,
                                'product_batch_id'      => $d['batch_id'],
                                'qty_deducted'          => $d['qty'],
                                'created_at'            => now(),
                                'updated_at'            => now(),
                            ]);
                        }
                    } elseif ($batchId) {
                        // Persist explicitly selected batch while in Draft SO or Un-posted SIN mode
                        DB::table('sale_item_batches')->insert([
                            'sale_item_id'          => $saleItem->id,
                            'delivery_note_item_id' => null,
                            'product_batch_id'      => $batchId,
                            'qty_deducted'          => $directPieces,
                            'created_at'            => now(),
                            'updated_at'            => now(),
                        ]);
                    }
                }

                $total_bill    += $postDiscSub;
                $total_gst     += $rowGstAmount;
                $total_inc_tax += $incTaxAmt;   // sum of WHT rupee amounts
                $total_adv_tax += $advTaxAmt;   // sum of Adv Tax rupee amounts
                $total_items += $totalPieces;
            }

            // Ensure no active Delivery Note item on this Sale was orphaned by deleting an already-dispatched product row
            if ($sale->id) {
                $orphanedDcItem = \App\Models\DeliveryNoteItem::with(['product', 'dcNote'])
                    ->whereNull('sale_item_id')
                    ->whereHas('dcNote', function ($q) use ($sale) {
                        $q->where('sale_id', $sale->id)->where('status', '!=', 'cancelled');
                    })
                    ->first();
                if ($orphanedDcItem) {
                    $pName = $orphanedDcItem->product->item_name ?? ('Product #' . $orphanedDcItem->product_id);
                    $dcNum = $orphanedDcItem->dcNote->dc_no ?? '';
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'product_id' => "Cannot remove '{$pName}' because it has already been dispatched on Delivery Note #{$dcNum}. Cancel or edit the Delivery Note first.",
                    ]);
                }
            }

            // Dynamically synchronize Sale Order status (draft / in_delivery / delivered) based on delivered quantities
            if ($normalizedMode === 'so') {
                $savedItems = SaleItem::where('sale_id', $sale->id)->get();
                $deliveredRows = 0;
                $allDelivered = $savedItems->isNotEmpty() && $savedItems->every(function ($si) use (&$deliveredRows) {
                    if ((float) $si->delivered_qty > 0) {
                        $deliveredRows++;
                    }
                    return (float) $si->total_pieces > 0 && ((float) $si->delivered_qty + 0.01 >= (float) $si->total_pieces);
                });

                if ($allDelivered) {
                    $status = 'delivered';
                } elseif ($deliveredRows > 0) {
                    $status = 'in_delivery';
                } else {
                    $status = ($sale->getOriginal('sale_status') === 'booked') ? 'booked' : 'draft';
                }
                $sale->sale_status = $status;
            }

            // Update Sale Totals
            $sale->total_bill_amount = $total_bill; // Pre-tax Pre-bill-disc
            $billDiscVal = (float) ($request->discount ?? 0);
            $billDiscType = $request->discount_type ?? 'amount';
            
            $calcBillDiscAmount = 0;
            if ($billDiscType === 'percent') {
                $calcBillDiscAmount = $total_bill * ($billDiscVal / 100);
            } else {
                $calcBillDiscAmount = $billDiscVal;
            }

            $sale->total_extradiscount = $calcBillDiscAmount;
            $sale->total_gst = $total_gst;
            $sale->total_inc_tax = $total_inc_tax;
            $sale->total_adv_tax = $total_adv_tax;
            
            $sale->total_freight  = (float)($request->freight_charges ?? $request->freight ?? $request->sum_freight ?? 0);
            $sale->total_expense  = (float)($request->extra_cost ?? $request->expense ?? $request->sum_expense ?? 0);
            $sale->total_fixed_tax = (float)($request->apply_gst ?? $request->sum_apply_gst ?? 0);

            // Pakistan Standard Net:
            // Invoice Total = (net_post_disc + freight + expense) + GST
            // Net Payable   = Invoice Total - WHT - Adv
            $netPostDisc        = $total_bill - $calcBillDiscAmount;
            $gstBase            = $netPostDisc + $sale->total_freight + $sale->total_expense;
            $invoiceTotal       = $gstBase + $total_gst;
            $sale->total_net    = $invoiceTotal - $total_inc_tax + $total_adv_tax;
            $sale->total_items = $total_items;

            // Store Payment Details for Persistence (Draft/Editing)
            $payAccounts = $request->payment_account_id ?? [];
            $payAmounts  = $request->payment_amount ?? [];
            $paymentData = [];
            $paidTotal   = 0.0;
            foreach($payAccounts as $idx => $accId) {
                if ($accId && ($payAmounts[$idx] ?? 0) > 0) {
                    $amt = (float)$payAmounts[$idx];
                    $paymentData[] = [
                        'account_id' => $accId,
                        'amount' => $amt
                    ];
                    $paidTotal += $amt;
                }
            }
            $sale->payment_details = $paymentData;
            $sale->cash = $request->filled('cash') ? (float) $request->cash : $paidTotal;
            $sale->change = ($sale->cash - $sale->total_net);

            // Calculate total_commission on tax-exclusive base (net amount minus GST & Sale Tax)
            if ($sale->commission_percentage !== null && floatval($sale->commission_percentage) > 0) {
                $gst = floatval($sale->total_gst ?? 0);
                $advTax = floatval($sale->total_adv_tax ?? 0);
                $taxExclusiveBase = max(0, floatval($sale->total_net) - $gst - $advTax);
                $sale->total_commission = round($taxExclusiveBase * (floatval($sale->commission_percentage) / 100), 2);
            }

            $sale->save();

            // 4. Handle Status Logic
            if ($status === 'post') {
                \Log::info('Proceeding to Auto-Receipt & Ledger logic for Sale #'.$sale->invoice_no);

                // 1. DEDUCT STOCK FROM WAREHOUSE for any direct (non-DC) items/quantities
                //    (handleStockImpact automatically skips DC-delivered quantities via delivered_qty)
                if (in_array($sale->mode, ['sin', 'srn'])) {
                    $this->handleStockImpact($sale, 'out');
                }

                // 2. LEGACY LEDGER: Post Invoice First (Increases Balance)
                // This ensures the CustomerLedger has the Debit entry before we potentially Credit it with a receipt.
                $this->updateLedger($sale);

                try {
                    $journalService = app(\App\Services\JournalEntryService::class);
                    $balanceService = app(\App\Services\BalanceService::class);

                    // Get account IDs dynamically
                    $arAccountId = $balanceService->getAccountsReceivableId($sale->branch_id);
                    $salesAccountId = $balanceService->getSalesRevenueId($sale->branch_id);
                    $date = $sale->sale_date ? \Carbon\Carbon::parse($sale->sale_date)->format('Y-m-d') : $sale->created_at->format('Y-m-d');
                    $custForVoucher = $sale->customer_relation ?? \App\Models\Customer::find($sale->customer_id);

                    // --- LEDGER POSTING (THE INVOICE) ---
                    // Post directly to journal entries without creating a separate Journal Voucher document.
                    // In proper ERP, the sale invoice itself is the source document that posts to GL.
                    if ($custForVoucher && $sale->total_net > 0 && $arAccountId && $salesAccountId) {
                        // Dr Accounts Receivable (Customer owes us money)
                        $journalService->recordEntry(
                            $sale,
                            $arAccountId,
                            $sale->total_net,
                            0,
                            "Sale Invoice #{$sale->invoice_no}",
                            $date,
                            $custForVoucher
                        );

                        // Cr Sales Revenue (Income earned)
                        $journalService->recordEntry(
                            $sale,
                            $salesAccountId,
                            0,
                            $sale->total_net,
                            "Sale Invoice #{$sale->invoice_no}",
                            $date
                        );
                    }

                    // --- AUTO RECEIPT (THE PAYMENT) ---
                    $transactionService = app(\App\Services\TransactionService::class);
                    $transactionService->createReceiptFromSale(
                        $sale,
                        $request->input('payment_account_id', []),
                        $request->input('payment_amount', [])
                    );
                } catch (\Throwable $e) {
                    \Log::error('Professional Ledger Posting Error: '.$e->getMessage());
                }
            }

            // If created from an Advance DC (or multiple DCs), link the Delivery Note(s)
            if (!empty($dcIds)) {
                \App\Models\DeliveryNote::whereIn('id', $dcIds)->update([
                    'sale_id' => $sale->id
                ]);
            }

            // If AJAX/JSON response needed
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'ok' => true,
                    'booking_id' => $sale->id,
                    'msg' => 'Sale '.ucfirst($status).' Successfully',
                    'invoice_url' => route('sales.invoice', $sale->id),
                ]);
            }

            return redirect()->route('sale.index')->with('success', 'Sale saved as '.$status);
        });

        // Trigger Credit Notifications after transaction commits
        if ($status === 'post') {
            try {
                $notificationService = app(\App\Services\CreditNotificationService::class);
                $notificationService->checkSaleOverdue($sale);
                if ($sale->customer_relation) {
                    $notificationService->checkCustomerCreditLimit($sale->customer_relation);
                }
            } catch (\Exception $e) {
                \Log::error('Credit Notification Error: ' . $e->getMessage());
            }
        }

        return redirect()->route('sale.index')->with('success', 'Sale saved as '.$status);
    }

    private function handleStockImpact(Sale $sale, $type = 'out')
    {
        // Type: 'out' (Sale Posted), 'in' (Sale Cancelled), 'return' (Returned)

        $sale->unsetRelation('items');
        $sale->load('items.product');

        $branchId = $sale->branch_id ?? 1;
        $fallbackWhId = Warehouse::where('branch_id', $branchId)->value('id') ?? Warehouse::value('id');

        foreach ($sale->items as $item) {
            $productId   = $item->product_id;
            $uomId       = $item->uom_id ?? null;
            $qtyPieces   = ($type === 'return')
                ? (float) ($item->total_pieces ?? 0)
                : max(0.0, (float) ($item->total_pieces ?? 0) - (float) ($item->delivered_qty ?? 0));

            if ($qtyPieces <= 0) {
                continue;
            }

            // Build exact per-warehouse mutations from direct sale_item_batches whenever available
            // so warehouse_stocks ALWAYS stays in sync with the actual batch(es) deducted/returned.
            $warehouseDeltas = [];
            if ($type !== 'return') {
                $directBatches = DB::table('sale_item_batches as sib')
                    ->join('product_batches as pb', 'pb.id', '=', 'sib.product_batch_id')
                    ->where('sib.sale_item_id', $item->id)
                    ->whereNull('sib.delivery_note_item_id')
                    ->select('pb.warehouse_id', 'pb.branch_id', 'sib.qty_deducted')
                    ->get();

                $sumFromBatches = 0.0;
                foreach ($directBatches as $dbRow) {
                    $bWhId = (int) $dbRow->warehouse_id;
                    $bQty  = (float) $dbRow->qty_deducted;
                    if ($bWhId > 0 && $bQty > 0) {
                        $warehouseDeltas[$bWhId] = ($warehouseDeltas[$bWhId] ?? 0.0) + $bQty;
                        $sumFromBatches += $bQty;
                    }
                }

                $unallocated = max(0.0, $qtyPieces - $sumFromBatches);
                if ($unallocated > 0.001) {
                    $itemWhId = (int) $item->warehouse_id;
                    $resolvedWhId = ($itemWhId > 0 && Warehouse::where('id', $itemWhId)->exists())
                        ? $itemWhId
                        : (int) ($fallbackWhId ?: $itemWhId);
                    if ($resolvedWhId > 0) {
                        $warehouseDeltas[$resolvedWhId] = ($warehouseDeltas[$resolvedWhId] ?? 0.0) + $unallocated;
                    }
                }
            }

            if (empty($warehouseDeltas)) {
                $itemWhId = (int) $item->warehouse_id;
                $resolvedWhId = ($itemWhId > 0 && Warehouse::where('id', $itemWhId)->exists())
                    ? $itemWhId
                    : (int) ($fallbackWhId ?: $itemWhId);
                if ($resolvedWhId > 0) {
                    $warehouseDeltas[$resolvedWhId] = $qtyPieces;
                }
            }

            if ($type === 'out') {
                foreach ($warehouseDeltas as $targetWhId => $deltaQty) {
                    $whObj = Warehouse::find($targetWhId);
                    $itemBranchId = $whObj?->branch_id ?? $branchId;
                    StockService::debit($productId, $uomId, (int) $targetWhId, (int) $itemBranchId, (float) $deltaQty);
                }

                // Movement log
                DB::table('stock_movements')->insert([
                    'product_id'  => $productId,
                    'type'        => 'out',
                    'qty'         => -$qtyPieces,
                    'ref_type'    => 'sale',
                    'ref_id'      => $sale->id,
                    'note'        => 'Sale Posted #'.$sale->invoice_no,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);

            } elseif ($type === 'in' || $type === 'return') {
                foreach ($warehouseDeltas as $targetWhId => $deltaQty) {
                    $whObj = Warehouse::find($targetWhId);
                    $itemBranchId = $whObj?->branch_id ?? $branchId;
                    StockService::credit($productId, $uomId, (int) $targetWhId, (int) $itemBranchId, (float) $deltaQty);
                }

                DB::table('stock_movements')->insert([
                    'product_id'  => $productId,
                    'type'        => 'in',
                    'qty'         => $qtyPieces,
                    'ref_type'    => 'sale_'.$type,
                    'ref_id'      => $sale->id,
                    'note'        => 'Sale '.ucfirst($type).' #'.$sale->invoice_no,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            }
        }
    }

    private function updateLedger(Sale $sale)
    {
        $customer_id = $sale->customer_id;
        if (! $customer_id) {
            return;
        }

        $ledger = CustomerLedger::where('customer_id', $customer_id)
            ->orderBy(\Illuminate\Support\Facades\DB::raw('DATE(created_at)'), 'desc')
            ->orderBy('id', 'desc')
            ->first();
        // Fallback: If no ledger, check Customer Master
        if (! $ledger) {
            $cust = \App\Models\Customer::find($customer_id);
            $prev_bal = $cust->opening_balance ?? $cust->previous_balance ?? 0;
        } else {
            $prev_bal = $ledger->closing_balance;
        }

        $new_bal = $prev_bal + $sale->total_net;

        \Log::info("Legacy Ledger (Invoice): Customer #{$customer_id}. Prev: {$prev_bal} + Sale: {$sale->total_net} = New: {$new_bal}");
        $createdAt = $sale->sale_date ? \Carbon\Carbon::parse($sale->sale_date)->setTime(date('H'), date('i'), date('s')) : now();

        CustomerLedger::create([
            'customer_id'      => $sale->customer_id,
            'branch_id'        => $sale->branch_id,
            'admin_or_user_id' => auth()->id() ?? 1,
            'description'      => "Sale Confirmed #{$sale->invoice_no}",
            'debit'            => (float)$sale->total_net,
            'credit'           => 0,
            'previous_balance' => $prev_bal,
            'opening_balance'  => 0,
            'closing_balance'  => $new_bal,
            'source_type'      => \App\Models\Sale::class,
            'source_id'        => $sale->id,
            'created_at'       => $createdAt,
        ]);

        $txService = app(\App\Services\TransactionService::class);
        if (method_exists($txService, 'recalculateCustomerLedger')) {
            $txService->recalculateCustomerLedger($customer_id);
        }
    }

    /**
     * Auto-generate receipt voucher when sale is posted
     */
    private function autoGenerateReceiptVoucher(Sale $sale, Request $request)
    {
        // Get account IDs from request (from receipt voucher section)
        $accountIds = $request->input('receipt_account_id', []);
        $amounts = $request->input('receipt_amount', []);

        // If no accounts selected, use default cash account
        if (empty($accountIds) || empty(array_filter($accountIds))) {
            $accountIds = [1]; // Default to account ID 1 (Cash)
            $amounts = [$sale->cash];
        }

        // Generate unique RVID
        $lastRV = \App\Models\ReceiptsVoucher::orderBy('id', 'desc')->first();
        $nextNumber = $lastRV ? (int) filter_var($lastRV->rvid, FILTER_SANITIZE_NUMBER_INT) + 1 : 1;
        $rvid = 'RV-'.str_pad($nextNumber, 4, '0', STR_PAD_LEFT);

        // Create receipt voucher
        \App\Models\ReceiptsVoucher::create([
            'rvid' => $rvid,
            'party_id' => $sale->customer_id,
            'type' => 'customer',
            'total_amount' => $sale->cash,
            'receipt_date' => now()->format('Y-m-d'),
            'row_account_id' => json_encode($accountIds),
            'row_account_head' => json_encode([]), // Can be populated if needed
            'row_amount' => json_encode($amounts),
            'remarks' => 'Auto-generated from Sale Invoice #'.$sale->invoice_no,
            'processed' => true, // Mark as processed since it's linked to sale
        ]);
    }

    private function _getSaleItems($sale)
    {
        $dcItemsBySaleItem = \App\Models\DeliveryNoteItem::whereHas('dcNote', function ($q) use ($sale) {
                $q->where('sale_id', $sale->id)->where('status', '!=', 'cancelled');
            })
            ->whereNotNull('sale_item_id')
            ->orderBy('id', 'asc')
            ->get()
            ->groupBy('sale_item_id');

        return $sale->items->map(function ($item) use ($dcItemsBySaleItem) {
            $linkedDcis = $dcItemsBySaleItem->get($item->id, collect());
            $firstDci = $linkedDcis->first();

            // Resolve batch(es) strictly from this specific SaleItem's batch links or its 1-to-1 DeliveryNoteItem
            $validLots = $item->batches
                ->pluck('batch_number')
                ->map(fn ($lot) => trim((string) $lot))
                ->filter(fn ($lot) => $lot !== '' && !in_array(strtoupper($lot), ['NO-BATCH', 'NO BATCH', 'DEFAULT', 'N/A', 'NONE', '-']))
                ->unique()
                ->values();

            $firstBatch = $item->batches->first();
            if (!$firstBatch && $firstDci && $firstDci->batch_id) {
                $firstBatch = \App\Models\ProductBatch::find($firstDci->batch_id);
            }

            if ($validLots->isNotEmpty()) {
                $lotNumber = $validLots->implode(', ');
            } elseif ($firstDci && !empty($firstDci->lot_number)) {
                $lotNumber = $firstDci->lot_number;
            } else {
                $lotNumber = $firstBatch->batch_number ?? '-';
            }

            if ($firstBatch && $firstBatch->exp_date) {
                $expDate = $firstBatch->exp_date->format('d/m/Y');
            } elseif ($firstDci && $firstDci->exp_date) {
                $expDate = \Carbon\Carbon::parse($firstDci->exp_date)->format('d/m/Y');
            } else {
                $expDate = '-';
            }

            return [
                'product_id' => $item->product_id,
                'item_name' => ($item->product_name ?? $item->product->item_name ?? 'Item') . ' ' . ($item->product->brand->name ?? ''),
                'item_code' => $item->product->item_code ?? '',
                'brand' => $item->product->brand->name ?? '',
                'unit' => $item->product->unit->name ?? '',
                'uom_name' => (function() use ($item) {
                    $factor = (int) ($item->uom_factor ?: (($item->total_pieces > 0 && (float)$item->qty > 0) ? round($item->total_pieces / (float)$item->qty) : 1));
                    return ($factor > 1) ? '1x' . $factor : ($item->product->unit->name ?? 'Piece');
                })(),
                'lot_number' => $lotNumber,
                'exp_date' => $expDate,
                'qty' => (int) $item->total_pieces,
                'qty_box' => (float) $item->qty,
                'total_pieces' => (int) $item->total_pieces,
                'loose_pieces' => (int) $item->loose_pieces,
                'free_qty' => (float) $item->free_qty,
                'free_total_pieces' => (float) $item->free_total_pieces,
                'hs_code' => $item->hs_code ?: ($item->product->hs_code ?? ''),
                'price' => (float) $item->price,
                'discount' => (float) $item->discount_percent,
                'discount_percent' => (float) $item->discount_percent,
                'discount_amount' => (float) $item->discount_amount,
                'total' => (float) $item->total,
                'gst' => (float) ($item->gst_percent ?? $item->gst ?? 0),
                'gst_percent' => (float) ($item->gst_percent ?? $item->gst ?? 0),
                'gst_amount' => (float) $item->gst_amount,
                'inc_tax' => (float) ($item->inc_tax ?? 0),
                'adv_tax' => (float) ($item->adv_tax ?? 0),
                'uom_factor' => (int) ($item->uom_factor ?: (($item->total_pieces > 0 && (float)$item->qty > 0) ? round($item->total_pieces / (float)$item->qty) : 1)),
                'color' => json_decode($item->color, true) ?? [],
                'pieces_per_box' => $item->product->pieces_per_box ?? 1,
                'price_per_piece' => ($item->total_pieces > 0) ? ($item->total / $item->total_pieces) : 0,
                'height' => $item->product->height ?? 0,
                'width' => $item->product->width ?? 0,
                'pieces_per_m2' => $item->product->pieces_per_m2 ?? 0,
                'size_mode' => $item->size_mode ?? $item->product->size_mode ?? 'std',
                'batches' => $item->batches->map(function ($b) {
                    return [
                        'batch_number' => $b->batch_number,
                        'exp_date' => $b->exp_date ? $b->exp_date->format('d-m-Y') : 'N/A',
                        'qty' => $b->pivot->qty_deducted,
                    ];
                })->toArray(),
            ];
        });
    }

    /**
     * Self-healing 1-to-1 resolver for sales that have active Delivery Notes (DCs).
     * Repairs any orphaned/misaligned DeliveryNoteItem -> SaleItem links and restores
     * missing sale_item_batches rows (e.g. from earlier edits or SO->SIN conversions),
     * while deducting any un-deducted direct additions on hybrid DC+Direct posted SINs.
     */
    private function syncAndResolveSaleItemBatches(Sale $sale): void
    {
        if (!$sale->exists) {
            return;
        }

        // Sale Orders (draft / in_delivery / delivered) use multi-DC partial delivery against single SO lines; leave them untouched.
        if (strtolower((string) $sale->mode) === 'so' || in_array($sale->sale_status, ['draft', 'in_delivery', 'delivered'])) {
            return;
        }

        $activeDcs = \App\Models\DeliveryNote::where('sale_id', $sale->id)
            ->where('status', '!=', 'cancelled')
            ->with('items')
            ->orderBy('id', 'asc')
            ->get();

        if ($activeDcs->isEmpty()) {
            return;
        }

        $dcItems = $activeDcs->flatMap(fn ($dc) => $dc->items)->sortBy('id')->values();
        if ($dcItems->isEmpty()) {
            return;
        }

        $saleItems = SaleItem::where('sale_id', $sale->id)->orderBy('id', 'asc')->get();
        if ($saleItems->isEmpty()) {
            return;
        }

        $saleItemsById = $saleItems->keyBy('id');

        // Check if every DC item is already cleanly paired and has its sale_item_batches row
        $needsRepair = false;
        foreach ($dcItems as $dci) {
            $linkedSi = $dci->sale_item_id ? $saleItemsById->get($dci->sale_item_id) : null;
            if (!$linkedSi || (int) $linkedSi->product_id !== (int) $dci->product_id) {
                $needsRepair = true;
                break;
            }
            if ($dci->batch_id) {
                $hasSib = DB::table('sale_item_batches')
                    ->where('delivery_note_item_id', $dci->id)
                    ->where('sale_item_id', $linkedSi->id)
                    ->exists();
                if (!$hasSib) {
                    $needsRepair = true;
                    break;
                }
            }
        }

        if (!$needsRepair) {
            $dcGroupedBySi = $dcItems->groupBy('sale_item_id');
            foreach ($saleItems as $si) {
                $dcSumForSi = (float) $dcGroupedBySi->get($si->id, collect())->sum('total_pieces');
                if ($dcSumForSi > (float) $si->total_pieces + 0.01 || abs((float) $si->delivered_qty - $dcSumForSi) > 0.01) {
                    $needsRepair = true;
                    break;
                }
            }
        }

        DB::transaction(function () use ($sale, $dcItems, $saleItems, $saleItemsById, $needsRepair) {
            if ($needsRepair) {
                $dciToSi = [];
                $siAssignedQty = [];
                $siLocked1To1 = [];

                foreach ($saleItems as $si) {
                    $siAssignedQty[$si->id] = 0.0;
                }

                $dcByProduct = $dcItems->groupBy('product_id');
                $siByProduct = $saleItems->groupBy('product_id');

                foreach ($dcByProduct as $pid => $pDcis) {
                    $pSis = $siByProduct->get($pid, collect())->values();
                    if ($pSis->isEmpty()) {
                        continue;
                    }

                    // Pass 1: Keep existing valid 1-to-1 exact-quantity matches
                    foreach ($pDcis as $dci) {
                        if ($dci->sale_item_id && isset($saleItemsById[$dci->sale_item_id])) {
                            $candSi = $saleItemsById[$dci->sale_item_id];
                            if (
                                (int) $candSi->product_id === (int) $pid
                                && empty($siLocked1To1[$candSi->id])
                                && abs((float) $candSi->total_pieces - (float) $dci->total_pieces) < 0.01
                            ) {
                                $dciToSi[$dci->id] = $candSi->id;
                                $siAssignedQty[$candSi->id] += (float) $dci->total_pieces;
                                $siLocked1To1[$candSi->id] = true;
                            }
                        }
                    }

                    // Pass 2: Pair remaining DC items by exact quantity match in chronological order
                    foreach ($pDcis as $dci) {
                        if (isset($dciToSi[$dci->id])) {
                            continue;
                        }
                        foreach ($pSis as $candSi) {
                            if (!empty($siLocked1To1[$candSi->id]) || $siAssignedQty[$candSi->id] > 0) {
                                continue;
                            }
                            if (abs((float) $candSi->total_pieces - (float) $dci->total_pieces) < 0.01) {
                                $dciToSi[$dci->id] = $candSi->id;
                                $siAssignedQty[$candSi->id] += (float) $dci->total_pieces;
                                $siLocked1To1[$candSi->id] = true;
                                break;
                            }
                        }
                    }

                    // Pass 3: Pair any remaining DC items into SaleItems that have enough remaining capacity
                    foreach ($pDcis as $dci) {
                        if (isset($dciToSi[$dci->id])) {
                            continue;
                        }
                        foreach ($pSis as $candSi) {
                            $remCap = (float) $candSi->total_pieces - $siAssignedQty[$candSi->id];
                            if ($remCap + 0.01 >= (float) $dci->total_pieces) {
                                $dciToSi[$dci->id] = $candSi->id;
                                $siAssignedQty[$candSi->id] += (float) $dci->total_pieces;
                                break;
                            }
                        }
                    }
                }

                // Persist repaired DC item links and sale_item_batches
                foreach ($dcItems as $dci) {
                    $targetSiId = $dciToSi[$dci->id] ?? null;
                    if ((int) ($dci->sale_item_id ?? 0) !== (int) ($targetSiId ?? 0)) {
                        \App\Models\DeliveryNoteItem::where('id', $dci->id)->update(['sale_item_id' => $targetSiId]);
                    }

                    $updatedSib = DB::table('sale_item_batches')
                        ->where('delivery_note_item_id', $dci->id)
                        ->update(['sale_item_id' => $targetSiId]);

                    if ($updatedSib === 0 && $targetSiId && $dci->batch_id) {
                        DB::table('sale_item_batches')->insert([
                            'sale_item_id'          => $targetSiId,
                            'delivery_note_item_id' => $dci->id,
                            'product_batch_id'      => $dci->batch_id,
                            'qty_deducted'          => (float) $dci->total_pieces,
                            'created_at'            => $dci->created_at ?? now(),
                            'updated_at'            => now(),
                        ]);
                    }
                }

                foreach ($saleItems as $si) {
                    $expectedDeliv = min((float) $si->total_pieces, $siAssignedQty[$si->id] ?? 0.0);
                    if (abs((float) $si->delivered_qty - $expectedDeliv) > 0.01) {
                        SaleItem::where('id', $si->id)->update(['delivered_qty' => $expectedDeliv]);
                        $si->delivered_qty = $expectedDeliv;
                    }
                }
            }

            // Heal any direct-added items on an already-posted hybrid SIN that missed batch/warehouse deduction
            if ($sale->sale_status === 'post' && in_array(strtolower((string) ($sale->mode ?? 'sin')), ['sin', 'srn'])) {
                $freshItems = SaleItem::where('sale_id', $sale->id)->orderBy('id', 'asc')->get();
                foreach ($freshItems as $si) {
                    $directPieces = max(0.0, (float) $si->total_pieces - (float) $si->delivered_qty);
                    if ($directPieces <= 0.01) {
                        continue;
                    }

                    $hasDirectBatchRow = DB::table('sale_item_batches')
                        ->where('sale_item_id', $si->id)
                        ->whereNull('delivery_note_item_id')
                        ->exists();

                    if (!$hasDirectBatchRow) {
                        try {
                            $resolvedWhId = (int) ($si->warehouse_id ?: (\App\Models\Warehouse::where('branch_id', $sale->branch_id)->value('id') ?? \App\Models\Warehouse::value('id') ?? 1));
                            $deductions = \App\Http\Controllers\ProductBatchController::deductFromBatches(
                                (int) $si->product_id,
                                $directPieces,
                                $resolvedWhId,
                                null,
                                (int) ($sale->branch_id ?: 1)
                            );
                            foreach ($deductions as $d) {
                                DB::table('sale_item_batches')->insert([
                                    'sale_item_id'          => $si->id,
                                    'delivery_note_item_id' => null,
                                    'product_batch_id'      => $d['batch_id'],
                                    'qty_deducted'          => $d['qty'],
                                    'created_at'            => now(),
                                    'updated_at'            => now(),
                                ]);
                            }

                            $whObj = Warehouse::find($resolvedWhId);
                            $itemBranchId = $whObj?->branch_id ?? ($sale->branch_id ?: 1);
                            StockService::debit((int) $si->product_id, $si->uom_id ?? null, $resolvedWhId, (int) $itemBranchId, $directPieces);
                            DB::table('stock_movements')->insert([
                                'product_id' => $si->product_id,
                                'type'       => 'out',
                                'qty'        => -$directPieces,
                                'ref_type'   => 'sale',
                                'ref_id'     => $sale->id,
                                'note'       => 'Sale Posted #' . $sale->invoice_no,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        } catch (\Throwable $e) {
                            \Log::warning("Auto-heal direct item batch/stock skipped for SaleItem #{$si->id}: " . $e->getMessage());
                        }
                    }
                }
            }
        });

        $sale->unsetRelation('items');
        $sale->load(['items.batches', 'items.product.unit', 'items.product.brand']);
    }

    /**
     * Generate a unique invoice number with duplicate checking
     */
    private function generateUniqueInvoiceNo($prefix = 'INV-')
    {
        $maxAttempts = 100;
        $attempt = 0;

        $prefixLen = strlen($prefix);
        $lastNumber = (int) (Sale::where('invoice_no', 'REGEXP', '^' . preg_quote($prefix, '/') . '[0-9]{1,6}$')
            ->selectRaw("MAX(CAST(SUBSTRING(invoice_no, " . ($prefixLen + 1) . ") AS UNSIGNED)) as max_num")
            ->value('max_num') ?? 0);

        do {
            $nextNumber = $lastNumber + 1 + $attempt;
            $invoiceNo = $prefix . str_pad($nextNumber, 4, '0', STR_PAD_LEFT);

            if (! Sale::where('invoice_no', $invoiceNo)->exists()) {
                return $invoiceNo;
            }

            $attempt++;
        } while ($attempt < $maxAttempts);

        // Fallback: use timestamp-based unique number
        return $prefix . date('YmdHis');
    }
}
