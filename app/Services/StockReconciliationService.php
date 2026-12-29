<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\ProductBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StockReconciliationService
{
    /**
     * Reconcile physical warehouse stock, batch quantities, and stock movements for all or specific products.
     *
     * @param int|null $productId
     * @return array
     */
    public static function reconcile(?int $productId = null): array
    {
        $products = Product::when($productId, fn($q) => $q->where('id', $productId))->get();
        $warehouses = Warehouse::all();
        $updatedProducts = 0;
        $updatedStocks = 0;
        $updatedBatches = 0;
        $updatedMovements = 0;
        $hasBranchOnSm = Schema::hasColumn('stock_movements', 'branch_id');

        foreach ($products as $p) {
            $pId = $p->id;
            $ppb = max(1, (int)($p->pieces_per_box ?? 1));

            // ── 1. Reconcile physical warehouse_stocks and product_batches ──
            foreach ($warehouses as $wh) {
                $whId = $wh->id;
                $branchId = $wh->branch_id ?? 1;

                // 1. Total Purchases in this warehouse
                $purchased = (float) DB::table('purchase_items')
                    ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
                    ->where('purchase_items.product_id', $pId)
                    ->where('purchase_items.warehouse_id', $whId)
                    ->where('purchases.status_purchase', '!=', 'draft')
                    ->sum(DB::raw("COALESCE(NULLIF(purchase_items.boxes_qty * COALESCE(purchase_items.pieces_per_box, 1), 0), NULLIF(purchase_items.qty * COALESCE(purchase_items.uom_factor, 1), 0), purchase_items.qty, 0)"));

                // 2. Direct Sales (including direct additions on DC-backed posted SINs, net of DC-covered quantities)
                $saleRowsInWh = DB::table('sale_items')
                    ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                    ->where('sale_items.product_id', $pId)
                    ->where('sale_items.warehouse_id', $whId)
                    ->whereIn('sales.sale_status', ['posted', 'post'])
                    ->select(
                        'sales.id as sale_id',
                        DB::raw("SUM(COALESCE(NULLIF(sale_items.total_pieces, 0), sale_items.qty * $ppb)) as sale_qty")
                    )
                    ->groupBy('sales.id')
                    ->get();

                $sold = 0.0;
                if ($saleRowsInWh->isNotEmpty()) {
                    $whSaleIds = $saleRowsInWh->pluck('sale_id')->all();
                    $dcOnWhSales = DB::table('delivery_note_items')
                        ->join('delivery_notes', 'delivery_notes.id', '=', 'delivery_note_items.dc_note_id')
                        ->whereIn('delivery_notes.sale_id', $whSaleIds)
                        ->where('delivery_note_items.product_id', $pId)
                        ->where('delivery_note_items.warehouse_id', $whId)
                        ->where('delivery_notes.status', '!=', 'cancelled')
                        ->select(
                            'delivery_notes.sale_id',
                            DB::raw("SUM(COALESCE(NULLIF(delivery_note_items.total_pieces, 0), delivery_note_items.qty * $ppb)) as dc_qty")
                        )
                        ->groupBy('delivery_notes.sale_id')
                        ->pluck('dc_qty', 'sale_id');

                    foreach ($saleRowsInWh as $srw) {
                        $sold += max(0.0, (float) $srw->sale_qty - (float) ($dcOnWhSales[$srw->sale_id] ?? 0));
                    }
                }

                // 3. Delivery Notes (DCs)
                $delivered = (float) DB::table('delivery_note_items')
                    ->join('delivery_notes', 'delivery_notes.id', '=', 'delivery_note_items.dc_note_id')
                    ->where('delivery_note_items.product_id', $pId)
                    ->where('delivery_note_items.warehouse_id', $whId)
                    ->where('delivery_notes.status', '!=', 'cancelled')
                    ->sum(DB::raw("COALESCE(NULLIF(delivery_note_items.total_pieces, 0), delivery_note_items.qty * $ppb)"));

                // 4. Sale Returns
                $saleReturns = (float) DB::table('sale_return_items')
                    ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
                    ->where('sale_return_items.product_id', $pId)
                    ->where('sale_return_items.warehouse_id', $whId)
                    ->where('sale_returns.status', 'posted')
                    ->sum('sale_return_items.qty');

                // 5. Purchase Returns
                $purchReturns = (float) DB::table('purchase_return_items')
                    ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
                    ->where('purchase_return_items.product_id', $pId)
                    ->where('purchase_return_items.warehouse_id', $whId)
                    ->sum('purchase_return_items.qty');

                // 6. Opening stock batches
                $openingStock = (float) DB::table('product_batches')
                    ->where('product_id', $pId)
                    ->where('warehouse_id', $whId)
                    ->where(function ($q) {
                        $q->where('source_type', 'opening_stock')
                          ->orWhereRaw("batch_number REGEXP '^[0]+$'");
                    })
                    ->sum(DB::raw("COALESCE(NULLIF(qty_received, 0), qty_remaining)"));

                // 7. Manual batch discards in this warehouse
                $discardedInWh = (float) DB::table('stock_movements as sm')
                    ->join('product_batches as pb', 'pb.id', '=', 'sm.ref_id')
                    ->where('sm.product_id', $pId)
                    ->where('sm.ref_type', 'batch_discard')
                    ->where('pb.warehouse_id', $whId)
                    ->sum(DB::raw('ABS(sm.qty)'));

                // 8. Manual stock adjustments in this warehouse
                $adjustedInWh = Schema::hasTable('stock_adjustments')
                    ? (float) DB::table('stock_adjustments')
                        ->where('product_id', $pId)
                        ->where('warehouse_id', $whId)
                        ->sum('qty_change')
                    : 0.0;

                // Real calculated net pieces
                $netRealPieces = max(0, $openingStock + $purchased - $sold - $delivered + $saleReturns - $purchReturns - $discardedInWh + $adjustedInWh);

                // Update / Sync warehouse_stocks
                $whStocks = WarehouseStock::where('warehouse_id', $whId)
                    ->where('product_id', $pId)
                    ->get();

                if ($whStocks->isNotEmpty()) {
                    $currentPieces = (float) $whStocks->sum('total_pieces');
                    if (abs($currentPieces - $netRealPieces) > 0.001) {
                        $firstRow = $whStocks->first();
                        $firstRow->total_pieces = $netRealPieces;
                        $firstRow->quantity = StockService::piecesToDisplay($netRealPieces, $ppb);
                        $firstRow->branch_id = $branchId;
                        $firstRow->save();

                        foreach ($whStocks->slice(1) as $otherRow) {
                            $otherRow->total_pieces = 0;
                            $otherRow->quantity = '0';
                            $otherRow->save();
                        }
                        $updatedStocks++;
                    }
                } elseif ($netRealPieces > 0) {
                    WarehouseStock::create([
                        'warehouse_id' => $whId,
                        'product_id'   => $pId,
                        'uom_id'       => null,
                        'branch_id'    => $branchId,
                        'total_pieces' => $netRealPieces,
                        'quantity'     => StockService::piecesToDisplay($netRealPieces, $ppb),
                    ]);
                    $updatedStocks++;
                }

                // Sync product_batches in this warehouse (real expiry dates before NULL expiry dates)
                $batches = ProductBatch::where('product_id', $pId)
                    ->where('warehouse_id', $whId)
                    ->orderByRaw('CASE WHEN exp_date IS NULL THEN 1 ELSE 0 END, exp_date ASC, id ASC')
                    ->get();

                if ($batches->isNotEmpty()) {
                    if ($netRealPieces <= 0) {
                        foreach ($batches as $b) {
                            $targetEmptyStatus = ($b->status === 'discarded') ? 'discarded' : 'consumed';
                            if ($b->qty_remaining > 0 || $b->status !== $targetEmptyStatus) {
                                $b->qty_remaining = 0;
                                $b->status = $targetEmptyStatus;
                                $b->save();
                                $updatedBatches++;
                            }
                        }
                    } else {
                        $batchIds = $batches->pluck('id')->all();

                        // Actual deductions tracked per batch (posted sales without DC link)
                        $sibSale = DB::table('sale_item_batches as sib')
                            ->join('sale_items as si', 'si.id', '=', 'sib.sale_item_id')
                            ->join('sales as s', 's.id', '=', 'si.sale_id')
                            ->whereIn('sib.product_batch_id', $batchIds)
                            ->whereNull('sib.delivery_note_item_id')
                            ->whereIn('s.sale_status', ['posted', 'post'])
                            ->select('sib.product_batch_id', DB::raw('SUM(sib.qty_deducted) as qty'))
                            ->groupBy('sib.product_batch_id')
                            ->pluck('qty', 'product_batch_id');

                        // Actual deductions tracked per batch (non-cancelled DCs)
                        $sibDc = DB::table('sale_item_batches as sib')
                            ->join('delivery_note_items as dni', 'dni.id', '=', 'sib.delivery_note_item_id')
                            ->join('delivery_notes as dn', 'dn.id', '=', 'dni.dc_note_id')
                            ->whereIn('sib.product_batch_id', $batchIds)
                            ->where('dn.status', '!=', 'cancelled')
                            ->select('sib.product_batch_id', DB::raw('SUM(sib.qty_deducted) as qty'))
                            ->groupBy('sib.product_batch_id')
                            ->pluck('qty', 'product_batch_id');

                        // Direct delivery_note_items.batch_id deductions not already in sale_item_batches
                        $dniDirect = DB::table('delivery_note_items as dni')
                            ->join('delivery_notes as dn', 'dn.id', '=', 'dni.dc_note_id')
                            ->leftJoin('sale_item_batches as sib', 'sib.delivery_note_item_id', '=', 'dni.id')
                            ->whereIn('dni.batch_id', $batchIds)
                            ->whereNull('sib.id')
                            ->where('dn.status', '!=', 'cancelled')
                            ->select('dni.batch_id as product_batch_id', DB::raw("SUM(COALESCE(NULLIF(dni.total_pieces, 0), dni.qty * $ppb)) as qty"))
                            ->groupBy('dni.batch_id')
                            ->pluck('qty', 'product_batch_id');

                        // Returns back to specific batches (if table exists)
                        $drniRet = Schema::hasTable('delivery_return_note_items')
                            ? DB::table('delivery_return_note_items')
                                ->whereIn('batch_id', $batchIds)
                                ->select('batch_id as product_batch_id', DB::raw('SUM(total_pieces) as qty'))
                                ->groupBy('batch_id')
                                ->pluck('qty', 'product_batch_id')
                            : collect();

                        // Manual discards tracked per batch
                        $batchDiscards = DB::table('stock_movements')
                            ->where('product_id', $pId)
                            ->where('ref_type', 'batch_discard')
                            ->whereIn('ref_id', $batchIds)
                            ->select('ref_id as product_batch_id', DB::raw('SUM(ABS(qty)) as qty'))
                            ->groupBy('ref_id')
                            ->pluck('qty', 'product_batch_id');

                        // Manual stock adjustment decreases per batch (increases are already in qty_received)
                        $batchAdjDecreases = Schema::hasTable('stock_adjustments')
                            ? DB::table('stock_adjustments')
                                ->where('product_id', $pId)
                                ->whereIn('product_batch_id', $batchIds)
                                ->where('qty_change', '<', 0)
                                ->select('product_batch_id', DB::raw('SUM(ABS(qty_change)) as qty'))
                                ->groupBy('product_batch_id')
                                ->pluck('qty', 'product_batch_id')
                            : collect();

                        $hasTracked = $sibSale->isNotEmpty() || $sibDc->isNotEmpty() || $dniDirect->isNotEmpty() || $drniRet->isNotEmpty() || $batchDiscards->isNotEmpty() || $batchAdjDecreases->isNotEmpty();

                        $expectedById = [];
                        if ($hasTracked) {
                            foreach ($batches as $b) {
                                $received = (float) $b->qty_received > 0 ? (float) $b->qty_received : (float) $b->qty_remaining;
                                $deducted = (float) ($sibSale[$b->id] ?? 0)
                                    + (float) ($sibDc[$b->id] ?? 0)
                                    + (float) ($dniDirect[$b->id] ?? 0)
                                    + (float) ($batchDiscards[$b->id] ?? 0)
                                    + (float) ($batchAdjDecreases[$b->id] ?? 0);
                                $returned = (float) ($drniRet[$b->id] ?? 0);
                                $expectedById[$b->id] = max(0.0, min($received, $received - $deducted + $returned));
                            }

                            // Reconcile any residual gap vs netRealPieces without resurrecting consumed batches
                            $delta = $netRealPieces - array_sum($expectedById);
                            if ($delta < -0.001) {
                                $toCut = -$delta;
                                foreach ($batches as $b) {
                                    if ($toCut <= 0) break;
                                    $cut = min($expectedById[$b->id], $toCut);
                                    $expectedById[$b->id] -= $cut;
                                    $toCut -= $cut;
                                }
                            } elseif ($delta > 0.001) {
                                $toAdd = $delta;
                                foreach ($batches->reverse() as $b) {
                                    if ($toAdd <= 0) break;
                                    $received = (float) $b->qty_received > 0 ? (float) $b->qty_received : (float) $b->qty_remaining;
                                    $room = max(0.0, $received - $expectedById[$b->id]);
                                    if ($room > 0) {
                                        $add = min($room, $toAdd);
                                        $expectedById[$b->id] += $add;
                                        $toAdd -= $add;
                                    }
                                }
                            }
                        } else {
                            // Fallback: align batches according to netRealPieces (FIFO/FEFO)
                            $allocated = 0;
                            foreach ($batches as $b) {
                                $received = (float) $b->qty_received > 0 ? (float) $b->qty_received : (float) $b->qty_remaining;
                                $needed = max(0, $netRealPieces - $allocated);
                                $newRemaining = min($received, $needed);
                                $expectedById[$b->id] = $newRemaining;
                                $allocated += $newRemaining;
                            }
                        }

                        foreach ($batches as $b) {
                            $newRemaining = $expectedById[$b->id];
                            $wasDiscarded = ($b->status === 'discarded') || ((float) ($batchDiscards[$b->id] ?? 0) > 0);
                            $newStatus = ($newRemaining <= 0)
                                ? ($wasDiscarded ? 'discarded' : 'consumed')
                                : (($b->exp_date && \Carbon\Carbon::parse($b->exp_date)->lt(now())) ? 'expired' : 'active');

                            if ($newStatus === 'discarded' && $b->status !== 'discarded') {
                                $statusCol = DB::selectOne("SHOW COLUMNS FROM `product_batches` LIKE 'status'");
                                $colType = strtolower((string) ($statusCol->Type ?? ''));
                                if ($colType !== '' && str_starts_with($colType, 'enum(') && !str_contains($colType, "'discarded'")) {
                                    $newStatus = 'consumed';
                                }
                            }

                            if (abs((float) $b->qty_remaining - $newRemaining) > 0.001 || $b->status !== $newStatus) {
                                $b->qty_remaining = $newRemaining;
                                $b->status = $newStatus;
                                $b->save();
                                $updatedBatches++;
                            }
                        }
                    }
                }
            }

            // ── 2. Compute per-sale direct (non-DC) expected quantities ──
            $allPostedSalesForProd = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sale_items.product_id', $pId)
                ->whereIn('sales.sale_status', ['posted', 'post'])
                ->select(
                    'sales.id as sale_id',
                    'sales.invoice_no',
                    'sales.sale_date',
                    'sales.created_at as sale_created_at',
                    'sales.branch_id as sale_branch_id',
                    DB::raw("SUM(COALESCE(NULLIF(sale_items.total_pieces, 0), sale_items.qty * $ppb)) as total_sale_pieces")
                )
                ->groupBy(
                    'sales.id',
                    'sales.invoice_no',
                    'sales.sale_date',
                    'sales.created_at',
                    'sales.branch_id'
                )
                ->get();

            $postedSaleIdsForProd = $allPostedSalesForProd->pluck('sale_id')->all();
            $dcTotalsBySaleId = empty($postedSaleIdsForProd)
                ? collect()
                : DB::table('delivery_note_items')
                    ->join('delivery_notes', 'delivery_notes.id', '=', 'delivery_note_items.dc_note_id')
                    ->whereIn('delivery_notes.sale_id', $postedSaleIdsForProd)
                    ->where('delivery_note_items.product_id', $pId)
                    ->where('delivery_notes.status', '!=', 'cancelled')
                    ->select(
                        'delivery_notes.sale_id',
                        DB::raw("SUM(COALESCE(NULLIF(delivery_note_items.total_pieces, 0), delivery_note_items.qty * $ppb)) as dc_qty")
                    )
                    ->groupBy('delivery_notes.sale_id')
                    ->pluck('dc_qty', 'sale_id');

            $fullyDcCoveredSaleIds = [];
            $saleGroups = collect();
            foreach ($allPostedSalesForProd as $sgRow) {
                $dcCovered = (float) ($dcTotalsBySaleId[$sgRow->sale_id] ?? 0);
                $directExpected = max(0.0, (float) $sgRow->total_sale_pieces - $dcCovered);
                if ($dcCovered > 0 && $directExpected <= 0.001) {
                    $fullyDcCoveredSaleIds[] = $sgRow->sale_id;
                } elseif ($directExpected > 0.001) {
                    $sgRow->total_sale_pieces = $directExpected;
                    $saleGroups->push($sgRow);
                }
            }

            // Clean up rogue duplicate sale movements ONLY on sales where 100% of quantity is covered by DCs
            if (!empty($fullyDcCoveredSaleIds)) {
                $duplicateSaleMovs = DB::table('stock_movements')
                    ->where('product_id', $pId)
                    ->whereIn('ref_type', ['sale', 'sale_in', 'sale_cancel'])
                    ->whereIn('ref_id', $fullyDcCoveredSaleIds)
                    ->delete();

                if ($duplicateSaleMovs > 0) {
                    $updatedMovements += $duplicateSaleMovs;
                }
            }

            // ── 3. Reconcile stock_movements for Delivery Notes (DCs) ──
            $dcGroups = DB::table('delivery_note_items')
                ->join('delivery_notes', 'delivery_notes.id', '=', 'delivery_note_items.dc_note_id')
                ->where('delivery_note_items.product_id', $pId)
                ->where('delivery_notes.status', '!=', 'cancelled')
                ->select(
                    'delivery_notes.id as dc_id',
                    'delivery_notes.dc_no',
                    'delivery_notes.delivery_type',
                    'delivery_notes.delivery_date',
                    'delivery_notes.created_at as dc_created_at',
                    'delivery_notes.branch_id as dc_branch_id',
                    DB::raw("SUM(COALESCE(NULLIF(delivery_note_items.total_pieces, 0), delivery_note_items.qty * $ppb)) as total_dc_pieces")
                )
                ->groupBy(
                    'delivery_notes.id',
                    'delivery_notes.dc_no',
                    'delivery_notes.delivery_type',
                    'delivery_notes.delivery_date',
                    'delivery_notes.created_at',
                    'delivery_notes.branch_id'
                )
                ->get();

            foreach ($dcGroups as $dcg) {
                $expectedPieces = (float) $dcg->total_dc_pieces;
                if ($expectedPieces <= 0) continue;

                $existingOut = (float) DB::table('stock_movements')
                    ->where('product_id', $pId)
                    ->where('ref_id', $dcg->dc_id)
                    ->whereIn('ref_type', ['dc', 'DC', 'delivery_note', 'DELIVERY_NOTE', 'donation'])
                    ->where(function ($q) {
                        $q->where('type', 'out')->orWhere('qty', '<', 0);
                    })
                    ->sum(DB::raw('ABS(qty)'));

                if ($existingOut < ($expectedPieces - 0.001)) {
                    $missingPieces = $expectedPieces - $existingOut;
                    $refType = ($dcg->delivery_type === 'donation') ? 'donation' : 'dc';
                    $movementNote = ($dcg->delivery_type === 'donation')
                        ? 'Donation/Sample DC #' . ($dcg->dc_no ?? $dcg->dc_id)
                        : 'DC #' . ($dcg->dc_no ?? $dcg->dc_id);

                    $movDate = $dcg->dc_created_at
                        ? date('Y-m-d H:i:s', strtotime($dcg->dc_created_at))
                        : ($dcg->delivery_date ? $dcg->delivery_date . ' 12:00:00' : now());

                    $ins = [
                        'product_id' => $pId,
                        'type'       => 'out',
                        'qty'        => -$missingPieces,
                        'ref_type'   => $refType,
                        'ref_id'     => $dcg->dc_id,
                        'note'       => $movementNote,
                        'created_at' => $movDate,
                        'updated_at' => $movDate,
                    ];
                    if ($hasBranchOnSm) {
                        $ins['branch_id'] = $dcg->dc_branch_id ?: 1;
                    }

                    DB::table('stock_movements')->insert($ins);
                    $updatedMovements++;
                }
            }

            // ── 4. Reconcile stock_movements for Direct Sales & Direct Additions ──

            foreach ($saleGroups as $sg) {
                $expectedPieces = (float) $sg->total_sale_pieces;
                if ($expectedPieces <= 0) continue;

                $outQty = (float) DB::table('stock_movements')
                    ->where('product_id', $pId)
                    ->where('ref_id', $sg->sale_id)
                    ->whereIn('ref_type', ['sale', 'SALE', 'SIN', 'sin', 'out'])
                    ->where(function ($q) {
                        $q->where('type', 'out')->orWhere('qty', '<', 0);
                    })
                    ->sum(DB::raw('ABS(qty)'));

                $inQty = (float) DB::table('stock_movements')
                    ->where('product_id', $pId)
                    ->where('ref_id', $sg->sale_id)
                    ->whereIn('ref_type', ['sale_in', 'sale_cancel', 'SALE_IN', 'SALE_CANCEL'])
                    ->where(function ($q) {
                        $q->where('type', 'in')->orWhere('qty', '>', 0);
                    })
                    ->sum(DB::raw('ABS(qty)'));

                $existingOut = max(0, $outQty - $inQty);

                if ($existingOut < ($expectedPieces - 0.001)) {
                    $missingPieces = $expectedPieces - $existingOut;
                    $movDate = $sg->sale_created_at
                        ? date('Y-m-d H:i:s', strtotime($sg->sale_created_at))
                        : ($sg->sale_date ? $sg->sale_date . ' 12:00:00' : now());

                    $ins = [
                        'product_id' => $pId,
                        'type'       => 'out',
                        'qty'        => -$missingPieces,
                        'ref_type'   => 'sale',
                        'ref_id'     => $sg->sale_id,
                        'note'       => 'Direct Sale #' . ($sg->invoice_no ?? $sg->sale_id),
                        'created_at' => $movDate,
                        'updated_at' => $movDate,
                    ];
                    if ($hasBranchOnSm) {
                        $ins['branch_id'] = $sg->sale_branch_id ?: 1;
                    }

                    DB::table('stock_movements')->insert($ins);
                    $updatedMovements++;
                }
            }

            // ── 5. Reconcile total net movements with netRealPieces ──
            DB::table('stock_movements')
                ->where('product_id', $pId)
                ->where('ref_type', 'ADJUSTMENT')
                ->where('note', 'Stock Reconciliation Auto-Adjustment')
                ->delete();

            $realTotalNetPieces = (float) DB::table('warehouse_stocks')
                ->where('product_id', $pId)
                ->sum('total_pieces');

            $totalMovementsNet = (float) DB::table('stock_movements')
                ->where('product_id', $pId)
                ->sum(DB::raw("CASE WHEN type = 'out' OR qty < 0 THEN -ABS(qty) ELSE ABS(qty) END"));

            $diff = $realTotalNetPieces - $totalMovementsNet;
            if (abs($diff) > 0.001) {
                $adjType = $diff > 0 ? 'in' : 'out';
                $adjQty = $diff; // positive for in, negative for out
                $dt = now();

                $ins = [
                    'product_id' => $pId,
                    'type'       => $adjType,
                    'qty'        => $adjQty,
                    'ref_type'   => 'ADJUSTMENT',
                    'ref_id'     => null,
                    'note'       => 'Stock Reconciliation Auto-Adjustment',
                    'created_at' => $dt,
                    'updated_at' => $dt,
                ];
                if ($hasBranchOnSm) {
                    $ins['branch_id'] = 1;
                }
                DB::table('stock_movements')->insert($ins);
                $updatedMovements++;
            }

            $updatedProducts++;
        }

        return [
            'success'            => true,
            'products_scanned'   => $updatedProducts,
            'stocks_updated'     => $updatedStocks,
            'batches_updated'    => $updatedBatches,
            'movements_updated'  => $updatedMovements,
            'message'            => "Stock synchronization completed. {$updatedStocks} warehouse stock records, {$updatedBatches} batch records, and {$updatedMovements} movement records aligned with transactions."
        ];
    }
}
