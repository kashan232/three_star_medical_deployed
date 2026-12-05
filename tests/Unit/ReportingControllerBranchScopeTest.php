<?php

namespace Tests\Unit;

use App\Http\Controllers\ReportingController;
use App\Models\User;
use Illuminate\Http\Request;
use Tests\TestCase;

class ReportingControllerBranchScopeTest extends TestCase
{
    public function test_super_admin_uses_selected_branch_by_default_and_can_select_all(): void
    {
        $user = new User();
        $user->usertype = 'super_admin';
        $this->actingAs($user);
        session(['super_admin_branch_id' => 7]);

        $controller = new class extends ReportingController {
            public function branchIdFor(Request $request): ?int
            {
                return $this->resolveSaleReportBranchId($request);
            }
        };

        $this->assertSame(7, $controller->branchIdFor(Request::create('/report/sale/fetch')));
        $this->assertNull($controller->branchIdFor(Request::create('/report/sale/fetch', 'GET', ['branch_id' => 'all'])));
        $this->assertSame(3, $controller->branchIdFor(Request::create('/report/sale/fetch', 'GET', ['branch_id' => '3'])));
    }

    public function test_non_super_admin_cannot_override_their_branch_in_sale_reports(): void
    {
        $user = new User();
        $user->usertype = 'admin';
        $user->branch_id = 5;
        $this->actingAs($user);

        $controller = new class extends ReportingController {
            public function branchIdFor(Request $request): ?int
            {
                return $this->resolveSaleReportBranchId($request);
            }
        };

        $this->assertSame(5, $controller->branchIdFor(Request::create('/report/sale/fetch', 'GET', ['branch_id' => 'all'])));
        $this->assertSame(5, $controller->branchIdFor(Request::create('/report/sale/fetch', 'GET', ['branch_id' => '3'])));
    }
}
