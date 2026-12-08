<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $badSales = DB::table('sales')
            ->where('invoice_no', 'REGEXP', '^SIN-[0-9]{10,}$')
            ->orderBy('id', 'asc')
            ->get(['id', 'invoice_no']);

        if ($badSales->isNotEmpty()) {
            DB::transaction(function () use ($badSales) {
                $nextNum = (int) (DB::table('sales')
                    ->where('invoice_no', 'REGEXP', '^SIN-[0-9]{1,6}$')
                    ->selectRaw('MAX(CAST(SUBSTRING(invoice_no, 5) AS UNSIGNED)) as max_num')
                    ->value('max_num') ?? 0);

                foreach ($badSales as $sale) {
                    do {
                        $nextNum++;
                        $newNo = 'SIN-' . str_pad($nextNum, 4, '0', STR_PAD_LEFT);
                    } while (DB::table('sales')->where('invoice_no', $newNo)->exists());

                    $oldNo = $sale->invoice_no;

                    DB::table('sales')
                        ->where('id', $sale->id)
                        ->update(['invoice_no' => $newNo]);

                    if (Schema::hasTable('customer_ledgers') && Schema::hasColumn('customer_ledgers', 'description')) {
                        DB::table('customer_ledgers')
                            ->where('description', 'LIKE', '%' . $oldNo . '%')
                            ->update([
                                'description' => DB::raw("REPLACE(description, " . DB::getPdo()->quote($oldNo) . ", " . DB::getPdo()->quote($newNo) . ")")
                            ]);
                    }

                    if (Schema::hasTable('journal_entries') && Schema::hasColumn('journal_entries', 'description')) {
                        DB::table('journal_entries')
                            ->where('description', 'LIKE', '%' . $oldNo . '%')
                            ->update([
                                'description' => DB::raw("REPLACE(description, " . DB::getPdo()->quote($oldNo) . ", " . DB::getPdo()->quote($newNo) . ")")
                            ]);
                    }

                    if (Schema::hasTable('receipts_vouchers') && Schema::hasColumn('receipts_vouchers', 'remarks')) {
                        DB::table('receipts_vouchers')
                            ->where('remarks', 'LIKE', '%' . $oldNo . '%')
                            ->update([
                                'remarks' => DB::raw("REPLACE(remarks, " . DB::getPdo()->quote($oldNo) . ", " . DB::getPdo()->quote($newNo) . ")")
                            ]);
                    }

                    if (Schema::hasTable('stock_movements') && Schema::hasColumn('stock_movements', 'note')) {
                        DB::table('stock_movements')
                            ->where('note', 'LIKE', '%' . $oldNo . '%')
                            ->update([
                                'note' => DB::raw("REPLACE(note, " . DB::getPdo()->quote($oldNo) . ", " . DB::getPdo()->quote($newNo) . ")")
                            ]);
                    }

                    if (Schema::hasTable('price_logs') && Schema::hasColumn('price_logs', 'source_ref')) {
                        DB::table('price_logs')
                            ->where('source_ref', $oldNo)
                            ->update(['source_ref' => $newNo]);
                    }
                }
            });
        }

        // Auto-delete this one-time migration file after execution
        if (file_exists(__FILE__)) {
            @unlink(__FILE__);
        }
    }

    public function down(): void
    {
        // One-time data fix; no rollback
    }
};
