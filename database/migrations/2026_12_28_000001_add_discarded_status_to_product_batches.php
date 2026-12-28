<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_batches')) {
            DB::statement("ALTER TABLE `product_batches` MODIFY `status` ENUM('active','expired','consumed','held','discarded') NOT NULL DEFAULT 'active'");
            DB::statement("ALTER TABLE `product_batches` MODIFY `source_type` ENUM('purchase','opening_stock','adjustment','auto_unbatched') NOT NULL DEFAULT 'purchase'");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('product_batches')) {
            DB::table('product_batches')->where('status', 'discarded')->update(['status' => 'consumed']);
            DB::table('product_batches')->where('source_type', 'auto_unbatched')->update(['source_type' => 'adjustment']);
            DB::statement("ALTER TABLE `product_batches` MODIFY `status` ENUM('active','expired','consumed','held') NOT NULL DEFAULT 'active'");
            DB::statement("ALTER TABLE `product_batches` MODIFY `source_type` ENUM('purchase','opening_stock','adjustment') NOT NULL DEFAULT 'purchase'");
        }
    }
};
