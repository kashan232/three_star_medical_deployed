<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id')->nullable()->index();
            $table->string('adjustment_no')->unique();
            $table->date('adjustment_date');
            $table->unsignedBigInteger('warehouse_id')->index();
            $table->unsignedBigInteger('product_id')->index();
            $table->unsignedBigInteger('product_batch_id')->nullable()->index();
            $table->decimal('old_qty', 14, 2)->default(0);
            $table->decimal('new_qty', 14, 2)->default(0);
            $table->decimal('qty_change', 14, 2)->default(0);
            $table->string('type', 20);
            $table->string('reason', 255);
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustments');
    }
};
