<?php

use App\Models\Customer;
use App\Services\DualPartyLedgerService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        // Reset all linked_vendor_id and re-link cleanly using deterministic branch-scoped matching
        DB::table('customers')->update(['linked_vendor_id' => null]);

        $service = app(DualPartyLedgerService::class);
        $customers = Customer::all();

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
        // Non-destructive data fix migration
    }
};
