<?php

namespace App\Http\Controllers;

use App\Http\Traits\BranchScoped;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockAdjustment;
use App\Models\Warehouse;
use App\Services\StockService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StockAdjustmentController extends Controller
{
    use BranchScoped;

    public function index(Request $request)
    {
        $branchId = $this->getBranchId();
        $search = $request->filled('search') ? trim($request->search) : null;
        $type = $request->filled('type') ? trim($request->type) : null;
        $dateFrom = $request->filled('date_from') ? $request->date_from : null;
        $dateTo = $request->filled('date_to') ? $request->date_to : null;

        $query = StockAdjustment::with(['branch', 'warehouse', 'product', 'batch', 'createdBy'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($type && in_array($type, ['increase', 'decrease'], true), fn ($q) => $q->where('type', $type))
            ->when($dateFrom, fn ($q) => $q->whereDate('adjustment_date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('adjustment_date', '<=', $dateTo))
            ->when($search, function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('adjustment_no', 'like', "%{$search}%")
                        ->orWhere('reason', 'like', "%{$search}%")
                        ->orWhere('remarks', 'like', "%{$search}%")
                        ->orWhereHas('product', fn ($pq) => $pq->where('item_name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%"))
                        ->orWhereHas('warehouse', fn ($wq) => $wq->where('warehouse_name', 'like', "%{$search}%"))
                        ->orWhereHas('batch', fn ($bq) => $bq->where('batch_number', 'like', "%{$search}%"));
                });
            })
            ->orderByDesc('adjustment_date')
            ->orderByDesc('id');

        $adjustments = $query->get();

        $baseScope = StockAdjustment::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId));
        $totalAdjustments = (int) (clone $baseScope)->count();
        $totalAdded = (float) (clone $baseScope)->where('type', 'increase')->sum('qty_change');
        $totalReduced = (float) abs((float) (clone $baseScope)->where('type', 'decrease')->sum('qty_change'));

        $warehouses = $branchId
            ? Warehouse::where('branch_id', $branchId)->orderBy('warehouse_name')->get()
            : collect();

        return view('admin_panel.stock_adjustments.index', compact(
            'adjustments',
            'warehouses',
            'branchId',
            'totalAdjustments',
            'totalAdded',
            'totalReduced',
            'search',
            'type',
            'dateFrom',
            'dateTo'
        ));
    }

    public function create()
    {
        $branchId = $this->getBranchId();
        if (! $branchId) {
            return redirect()
                ->route('stock.adjustments.index')
                ->with('error', 'Please select a specific branch from the top switcher before adjusting stock. Operations cannot be performed under "All Branches".');
        }

        $branch = Branch::find($branchId);
        $branchName = $branch ? $branch->name : 'Head Office';
        $warehouses = Warehouse::where('branch_id', $branchId)->orderBy('warehouse_name')->get();

        return view('admin_panel.stock_adjustments.create', compact(
            'branchId',
            'branchName',
            'warehouses'
        ));
    }

    public function getProductBatches(Request $request)
    {
        $request->validate([
            'product_id'   => 'required|exists:products,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
        ]);

        $branchId = $this->getBranchId();
        $productId = (int) $request->product_id;
        $requestedWhId = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;

        $product = Product::with(['category_relation', 'brand', 'unit', 'packings'])->findOrFail($productId);
        $ppb = max(1, (int) ($product->pieces_per_box ?: 1));

        $formatPieces = function (float $pieces) use ($ppb): string {
            $cleanPieces = rtrim(rtrim(number_format($pieces, 2, '.', ''), '0'), '.');
            if ($ppb <= 1) {
                return "{$cleanPieces} Pcs";
            }
            $absInt = (int) floor(abs($pieces));
            $boxes = intdiv($absInt, $ppb);
            $loose = $absInt % $ppb;
            $sign = $pieces < 0 ? '-' : '';
            if ($boxes > 0 && $loose > 0) {
                return "{$sign}{$boxes} Box + {$loose} Pcs";
            }
            if ($boxes > 0) {
                return "{$sign}{$boxes} Box";
            }
            return "{$cleanPieces} Pcs";
        };

        $branchWarehouses = Warehouse::when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('warehouse_name')
            ->get(['id', 'warehouse_name']);

        $warehouseStocks = [];
        $totalBranchStock = 0.0;
        $suggestedWhId = $requestedWhId;
        $maxStockSeen = -1.0;

        foreach ($branchWarehouses as $wh) {
            $qty = (float) StockService::totalBalance($productId, (int) $wh->id);
            $batchCount = (int) ProductBatch::where('product_id', $productId)
                ->where('warehouse_id', $wh->id)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->count();
            $totalBranchStock += $qty;

            $warehouseStocks[] = [
                'warehouse_id'   => (int) $wh->id,
                'warehouse_name' => $wh->warehouse_name,
                'total_pieces'   => $qty,
                'boxes_display'  => $formatPieces($qty),
                'batch_count'    => $batchCount,
            ];

            if (! $suggestedWhId && ($qty > $maxStockSeen || ($qty === 0.0 && $batchCount > 0 && $maxStockSeen < 0))) {
                if ($qty > 0 || $batchCount > 0) {
                    $maxStockSeen = $qty;
                    $suggestedWhId = (int) $wh->id;
                }
            }
        }

        if (! $suggestedWhId && $branchWarehouses->isNotEmpty()) {
            $suggestedWhId = (int) $branchWarehouses->first()->id;
        }

        $totalWarehouseStock = $suggestedWhId
            ? (float) StockService::totalBalance($productId, $suggestedWhId)
            : 0.0;

        $batchesQuery = ProductBatch::where('product_id', $productId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));
        if ($suggestedWhId) {
            $batchesQuery->where('warehouse_id', $suggestedWhId);
        }

        $batches = $batchesQuery
            ->orderByRaw('CASE WHEN exp_date IS NULL THEN 1 ELSE 0 END, exp_date ASC, id ASC')
            ->get(['id', 'warehouse_id', 'batch_number', 'mfg_date', 'exp_date', 'qty_received', 'qty_remaining', 'status', 'source_type']);

        $formatted = $batches->map(function ($b) use ($formatPieces) {
            $isNoBatch = in_array(strtoupper(trim((string) $b->batch_number)), ['NO-BATCH', 'NO BATCH', 'DEFAULT', 'N/A', 'NONE', '']);
            $isNoExp = ! $b->exp_date || $b->exp_date->year >= 2090;
            $qtyRem = (float) $b->qty_remaining;
            $qtyRec = (float) $b->qty_received;

            $labelParts = [];
            $labelParts[] = $isNoBatch ? 'No Batch' : ('Lot: ' . $b->batch_number);
            if (! $isNoExp) {
                $labelParts[] = 'Exp: ' . $b->exp_date->format('d M Y');
            }
            $labelParts[] = 'Qty: ' . rtrim(rtrim(number_format($qtyRem, 2, '.', ''), '0'), '.') . ' Pcs';

            return [
                'id'            => $b->id,
                'warehouse_id'  => (int) $b->warehouse_id,
                'batch_number'  => $isNoBatch ? 'NO-BATCH' : $b->batch_number,
                'mfg_date'      => $b->mfg_date ? $b->mfg_date->format('d M Y') : '-',
                'exp_date'      => (! $isNoExp && $b->exp_date) ? $b->exp_date->format('Y-m-d') : '',
                'exp_label'     => (! $isNoExp && $b->exp_date) ? $b->exp_date->format('d M Y') : 'No Expiry',
                'qty_received'  => $qtyRec,
                'qty_remaining' => $qtyRem,
                'boxes_display' => $formatPieces($qtyRem),
                'status'        => $b->status ?: 'active',
                'source_type'   => $b->source_type ?: 'purchase',
                'label'         => implode(' | ', $labelParts),
            ];
        })->values();

        return response()->json([
            'product' => [
                'id'             => (int) $product->id,
                'item_name'      => $product->item_name,
                'item_code'      => $product->item_code ?: '-',
                'hs_code'        => $product->hs_code ?: '-',
                'category'       => $product->category_relation->name ?? '-',
                'brand'          => $product->brand->name ?? '-',
                'unit'           => $product->unit->name ?? 'Piece',
                'size_mode'      => $product->size_mode ?? 'by_pieces',
                'pieces_per_box' => $ppb,
                'purchase_price' => (float) ($product->purchase_price_per_piece ?? 0),
                'sale_price'     => (float) ($product->sale_price_per_piece ?? 0),
                'packings'       => $product->packings->map(fn ($u) => [
                    'name'           => $u->name,
                    'pieces_per_box' => (int) ($u->pieces_per_box ?: 1),
                ])->values(),
            ],
            'resolved_warehouse_id' => $suggestedWhId,
            'total_branch_stock'    => $totalBranchStock,
            'total_branch_display'  => $formatPieces($totalBranchStock),
            'total_warehouse_stock' => $totalWarehouseStock,
            'total_wh_display'      => $formatPieces($totalWarehouseStock),
            'warehouse_stocks'      => $warehouseStocks,
            'batches'               => $formatted,
        ]);
    }

    public function store(Request $request)
    {
        $branchId = $this->getBranchId();
        if (! $branchId) {
            return redirect()
                ->route('stock.adjustments.index')
                ->with('error', 'Please select a specific branch from the top switcher before adjusting stock. Operations cannot be performed under "All Branches".')
                ->withInput();
        }

        $validated = $request->validate([
            'warehouse_id'     => 'required|exists:warehouses,id',
            'product_id'       => 'required|exists:products,id',
            'product_batch_id' => 'nullable|exists:product_batches,id',
            'adjustment_mode'  => 'nullable|in:set,add,subtract',
            'adjustment_date'  => 'required|date',
            'new_qty'          => 'required|numeric|min:0',
            'reason'           => 'required|string|max:255',
            'remarks'          => 'nullable|string|max:1000',
            'batch_number'     => 'nullable|string|max:100',
            'exp_date'         => 'nullable|date',
        ]);

        $warehouse = Warehouse::findOrFail($validated['warehouse_id']);
        if ((int) $warehouse->branch_id !== (int) $branchId) {
            return redirect()
                ->route('stock.adjustments.index')
                ->with('error', 'Selected warehouse does not belong to the active branch.')
                ->withInput();
        }

        try {
            $adjustment = DB::transaction(function () use ($validated, $branchId) {
                $warehouseId = (int) $validated['warehouse_id'];
                $productId = (int) $validated['product_id'];
                $inputQty = round((float) $validated['new_qty'], 2);
                $mode = $validated['adjustment_mode'] ?? 'set';
                $date = Carbon::parse($validated['adjustment_date'])->format('Y-m-d');
                $reason = trim($validated['reason']);
                $remarks = $validated['remarks'] ?? null;

                if (! empty($validated['product_batch_id'])) {
                    $batch = ProductBatch::where('id', (int) $validated['product_batch_id'])
                        ->lockForUpdate()
                        ->firstOrFail();

                    if (
                        (int) $batch->product_id !== $productId ||
                        (int) $batch->warehouse_id !== $warehouseId ||
                        (int) $batch->branch_id !== (int) $branchId
                    ) {
                        throw new \RuntimeException('Selected batch does not match the product, warehouse, or active branch.');
                    }

                    $oldQty = round((float) $batch->qty_remaining, 2);

                    if ($mode === 'add') {
                        if ($inputQty <= 0) {
                            throw new \RuntimeException('Quantity to add must be greater than 0.');
                        }
                        $newQty = round($oldQty + $inputQty, 2);
                    } elseif ($mode === 'subtract') {
                        if ($inputQty <= 0) {
                            throw new \RuntimeException('Quantity to subtract must be greater than 0.');
                        }
                        $newQty = round($oldQty - $inputQty, 2);
                        if ($newQty < 0) {
                            throw new \RuntimeException("Cannot subtract {$inputQty} pcs. Current batch only has {$oldQty} pcs.");
                        }
                    } else {
                        $newQty = $inputQty;
                    }

                    $delta = round($newQty - $oldQty, 2);

                    if (abs($delta) < 0.001) {
                        throw new \RuntimeException('New quantity is the same as the current batch quantity. No adjustment needed.');
                    }

                    $batch->qty_remaining = $newQty;
                    if ($delta > 0) {
                        $batch->qty_received = round((float) $batch->qty_received + $delta, 2);
                    }
                    $batch->status = $this->resolveBatchStatus($newQty, $batch->exp_date);
                    $batch->save();
                } else {
                    if ($mode === 'subtract') {
                        throw new \RuntimeException('Cannot subtract from a new batch. Please select an existing batch first.');
                    }
                    $newQty = $inputQty;
                    if ($newQty <= 0) {
                        throw new \RuntimeException('New adjustment batch quantity must be greater than 0.');
                    }

                    $oldQty = 0.0;
                    $delta = $newQty;

                    $rawBatch = trim((string) ($validated['batch_number'] ?? ''));
                    $isNoBatch = empty($rawBatch) || in_array(strtoupper($rawBatch), ['NO-BATCH', 'NO BATCH', 'DEFAULT', 'N/A', 'NONE']);
                    $batchNo = $isNoBatch ? 'NO-BATCH' : $rawBatch;
                    $expDate = ! empty($validated['exp_date']) ? $validated['exp_date'] : null;

                    $batch = ProductBatch::create([
                        'branch_id'     => $branchId,
                        'product_id'    => $productId,
                        'warehouse_id'  => $warehouseId,
                        'batch_number'  => $batchNo,
                        'exp_date'      => $expDate,
                        'qty_received'  => $newQty,
                        'qty_remaining' => $newQty,
                        'source_type'   => 'adjustment',
                        'status'        => $this->resolveBatchStatus($newQty, $expDate),
                    ]);
                }

                // Sync live warehouse stock
                if ($delta > 0) {
                    StockService::credit($productId, null, $warehouseId, (int) $branchId, $delta);
                } else {
                    StockService::debit($productId, null, $warehouseId, (int) $branchId, abs($delta));
                }

                $type = $delta > 0 ? 'increase' : 'decrease';
                $adjustmentNo = StockAdjustment::generateAdjustmentNo((int) $branchId);

                $adj = StockAdjustment::create([
                    'branch_id'        => $branchId,
                    'adjustment_no'    => $adjustmentNo,
                    'adjustment_date'  => $date,
                    'warehouse_id'     => $warehouseId,
                    'product_id'       => $productId,
                    'product_batch_id' => $batch->id,
                    'old_qty'          => $oldQty,
                    'new_qty'          => $newQty,
                    'qty_change'       => $delta,
                    'type'             => $type,
                    'reason'           => $reason,
                    'remarks'          => $remarks,
                    'created_by'       => auth()->id(),
                ]);

                $movement = [
                    'product_id' => $productId,
                    'type'       => $delta > 0 ? 'in' : 'out',
                    'qty'        => $delta,
                    'ref_type'   => 'ADJ',
                    'ref_id'     => $adj->id,
                    'note'       => "Stock Adjustment #{$adjustmentNo}: {$reason}" . ($remarks ? " - {$remarks}" : ''),
                    'created_at' => Carbon::parse($date)->setTime((int) date('H'), (int) date('i'), (int) date('s')),
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('stock_movements', 'branch_id')) {
                    $movement['branch_id'] = $branchId;
                }
                DB::table('stock_movements')->insert($movement);

                return $adj;
            });

            return redirect()
                ->route('stock.adjustments.index')
                ->with('success', "Stock adjustment {$adjustment->adjustment_no} saved successfully and synced with Batch, Warehouse Stock, and Product Ledger.");
        } catch (\Throwable $e) {
            return redirect()
                ->route('stock.adjustments.index')
                ->with('error', $e->getMessage())
                ->withInput();
        }
    }

    public function destroy($id)
    {
        $branchId = $this->getBranchId();
        if (! $branchId) {
            return redirect()
                ->route('stock.adjustments.index')
                ->with('error', 'Please select a specific branch from the top switcher before reverting a stock adjustment.');
        }

        try {
            DB::transaction(function () use ($id, $branchId) {
                $adj = StockAdjustment::findOrFail($id);
                if ((int) $adj->branch_id !== (int) $branchId) {
                    throw new \RuntimeException('This adjustment does not belong to the active branch.');
                }

                $delta = (float) $adj->qty_change;
                $batch = $adj->product_batch_id
                    ? ProductBatch::where('id', $adj->product_batch_id)->lockForUpdate()->first()
                    : null;

                if ($batch) {
                    $revertedRemaining = round((float) $batch->qty_remaining - $delta, 2);
                    if ($revertedRemaining < -0.001) {
                        throw new \RuntimeException('Cannot revert this adjustment because the adjusted stock has already been sold or dispatched.');
                    }

                    if ($delta > 0) {
                        StockService::debit($adj->product_id, null, $adj->warehouse_id, (int) $branchId, $delta);
                    } else {
                        StockService::credit($adj->product_id, null, $adj->warehouse_id, (int) $branchId, abs($delta));
                    }

                    $isCreatedByThisAdj = $batch->source_type === 'adjustment'
                        && abs((float) $adj->old_qty) < 0.001
                        && abs($revertedRemaining) < 0.001
                        && ! DB::table('sale_item_batches')->where('product_batch_id', $batch->id)->exists()
                        && StockAdjustment::where('product_batch_id', $batch->id)->where('id', '!=', $adj->id)->doesntExist();

                    if ($isCreatedByThisAdj) {
                        $batch->delete();
                    } else {
                        $batch->qty_remaining = max(0, $revertedRemaining);
                        if ($delta > 0) {
                            $batch->qty_received = max(0, round((float) $batch->qty_received - $delta, 2));
                        }
                        $batch->status = $this->resolveBatchStatus((float) $batch->qty_remaining, $batch->exp_date);
                        $batch->save();
                    }
                } else {
                    if ($delta > 0) {
                        StockService::debit($adj->product_id, null, $adj->warehouse_id, (int) $branchId, $delta);
                    } else {
                        StockService::credit($adj->product_id, null, $adj->warehouse_id, (int) $branchId, abs($delta));
                    }
                }

                DB::table('stock_movements')
                    ->where('ref_type', 'ADJ')
                    ->where('ref_id', $adj->id)
                    ->delete();

                $adj->delete();
            });

            return redirect()
                ->route('stock.adjustments.index')
                ->with('success', 'Stock adjustment reverted and stock restored successfully.');
        } catch (\Throwable $e) {
            return redirect()
                ->route('stock.adjustments.index')
                ->with('error', $e->getMessage());
        }
    }

    private function resolveBatchStatus(float $qtyRemaining, $expDate): string
    {
        if ($qtyRemaining <= 0) {
            return 'consumed';
        }
        if ($expDate) {
            $exp = Carbon::parse($expDate);
            if ($exp->year < 2090 && $exp->lt(now()->startOfDay())) {
                return 'expired';
            }
        }
        return 'active';
    }
}
