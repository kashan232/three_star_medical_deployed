<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales') && ! Schema::hasColumn('sales', 'is_gst_invoice')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->boolean('is_gst_invoice')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'is_gst_invoice')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('is_gst_invoice');
            });
        }
    }
};
