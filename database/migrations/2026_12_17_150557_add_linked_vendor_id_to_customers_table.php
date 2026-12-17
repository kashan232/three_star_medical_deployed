<?php

use App\Models\Customer;
use App\Services\DualPartyLedgerService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('customers', 'linked_vendor_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->unsignedBigInteger('linked_vendor_id')->nullable()->after('id')->index();
            });
        }

        // Auto-link existing dual-party customers & vendors (deterministic branch-scoped matching only)
        $service = app(DualPartyLedgerService::class);
        $customers = Customer::whereNull('linked_vendor_id')->get();

        foreach ($customers as $customer) {
            $twin = $service->findTwinVendor($customer);

            if ($twin) {
                $customer->linked_vendor_id = $twin->id;
                $customer->saveQuietly();
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('customers', 'linked_vendor_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropIndex(['linked_vendor_id']);
                $table->dropColumn('linked_vendor_id');
            });
        }
    }
};
