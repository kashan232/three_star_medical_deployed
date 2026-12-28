<?php

use App\Services\StockReconciliationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Reconcile only products that have purchase batches whose qty_remaining < qty_received
        // without any tracked sale_item_batches or delivery_note_items deduction.
        $affectedProductIds = DB::table('product_batches as pb')
            ->leftJoin('sale_item_batches as sib', 'sib.product_batch_id', '=', 'pb.id')
            ->leftJoin('delivery_note_items as dni', 'dni.batch_id', '=', 'pb.id')
            ->where('pb.source_type', 'purchase')
            ->whereRaw('pb.qty_remaining + 0.001 < pb.qty_received')
            ->whereNull('sib.id')
            ->whereNull('dni.id')
            ->distinct()
            ->pluck('pb.product_id');

        foreach ($affectedProductIds as $productId) {
            StockReconciliationService::reconcile((int) $productId);
        }

        // Auto-delete this one-time migration file after execution
        if (file_exists(__FILE__)) {
            @unlink(__FILE__);
        }
    }

    public function down(): void
    {
        // One-time batch alignment fix; no rollback
    }
};
