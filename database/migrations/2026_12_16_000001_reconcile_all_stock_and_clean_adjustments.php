<?php

use App\Services\StockReconciliationService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        StockReconciliationService::reconcile(null);

        if (file_exists(__FILE__)) {
            @unlink(__FILE__);
        }
    }

    public function down(): void
    {
        // One-time stock reconciliation; no rollback
    }
};
