<?php

use App\Models\Customer;
use App\Models\Vendor;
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

        // Auto-link existing dual-party customers & vendors
        $service = app(DualPartyLedgerService::class);
        $vendors = Vendor::all();
        $customers = Customer::whereNull('linked_vendor_id')->get();

        foreach ($customers as $customer) {
            $twin = $service->findTwinVendor($customer);

            if (!$twin) {
                $cName = DualPartyLedgerService::cleanBaseName($customer->customer_name ?? '');
                if (strlen($cName) >= 5) {
                    $bestVendor = null;
                    $bestPct = 0;
                    foreach ($vendors as $v) {
                        $vName = DualPartyLedgerService::cleanBaseName($v->name ?? '');
                        if (strlen($vName) < 5) continue;
                        similar_text($cName, $vName, $pct);
                        if ($pct >= 88 && $pct > $bestPct) {
                            $bestPct = $pct;
                            $bestVendor = $v;
                        }
                    }
                    $twin = $bestVendor;
                }
            }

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
