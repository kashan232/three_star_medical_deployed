<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rent_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id')->nullable()->index();
            $table->string('receipt_no')->unique();
            $table->string('shop_name');
            $table->string('rent_month', 7)->index();
            $table->date('receipt_date');
            $table->decimal('amount', 14, 2);
            $table->unsignedBigInteger('account_id')->index();
            $table->unsignedBigInteger('income_account_id')->nullable();
            $table->string('status', 20)->default('received');
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rent_receipts');
    }
};
