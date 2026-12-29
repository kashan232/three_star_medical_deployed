<?php

use App\Services\StockReconciliationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $fakeBatches = DB::table('product_batches as pb')
            ->where('pb.source_type', 'opening_stock')
            ->where('pb.batch_number', 'NO-BATCH')
            ->whereNull('pb.exp_date')
            ->whereNull('pb.mfg_date')
            ->where('pb.qty_remaining', '<=', 0)
            ->where('pb.status', 'consumed')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('stock_movements as sm')
                    ->whereColumn('sm.ref_id', 'pb.id')
                    ->where('sm.ref_type', 'INIT');
            })
            ->select('pb.id', 'pb.product_id')
            ->get();

        if ($fakeBatches->isNotEmpty()) {
            $batchIds = $fakeBatches->pluck('id')->all();
            $productIds = $fakeBatches->pluck('product_id')->unique()->values()->all();

            DB::table('product_batches')
                ->whereIn('id', $batchIds)
                ->update(['source_type' => 'adjustment']);

            foreach ($productIds as $productId) {
                StockReconciliationService::reconcile((int) $productId);
            }
        }

        // Auto-delete this one-time migration file after execution
        if (file_exists(__FILE__)) {
            @unlink(__FILE__);
        }
    }

    public function down(): void
    {
        // One-time cleanup of auto-created fallback batches; no rollback
    }
};
