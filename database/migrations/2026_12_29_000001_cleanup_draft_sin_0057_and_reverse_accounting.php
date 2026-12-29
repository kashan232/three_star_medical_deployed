<?php

use App\Models\Sale;
use App\Services\TransactionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $sale = Sale::with('items')
            ->where('invoice_no', 'SIN-0057')
            ->where('sale_status', 'draft')
            ->first();

        if ($sale) {
            $hasActiveDc = DB::table('delivery_notes')
                ->where('sale_id', $sale->id)
                ->where('status', '!=', 'cancelled')
                ->exists();

            if (! $hasActiveDc) {
                DB::transaction(function () use ($sale) {
                    app(TransactionService::class)->reverseSaleAccounting($sale);

                    DB::table('delivery_notes')
                        ->where('sale_id', $sale->id)
                        ->where('status', 'cancelled')
                        ->update(['sale_id' => null]);

                    $sale->items()->delete();
                    $sale->delete();
                });
            }
        }

        // Auto-delete this one-time migration file after execution
        if (file_exists(__FILE__)) {
            @unlink(__FILE__);
        }
    }

    public function down(): void
    {
        // One-time cleanup of superseded draft SIN-0057; no rollback
    }
};
