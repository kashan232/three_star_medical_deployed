<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('hr_payrolls', 'payment_revert_snapshot')) {
            Schema::table('hr_payrolls', function (Blueprint $table) {
                $table->json('payment_revert_snapshot')->nullable()->after('payment_notes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hr_payrolls', 'payment_revert_snapshot')) {
            Schema::table('hr_payrolls', function (Blueprint $table) {
                $table->dropColumn('payment_revert_snapshot');
            });
        }
    }
};
