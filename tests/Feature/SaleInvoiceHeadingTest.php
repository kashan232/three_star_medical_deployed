<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Services\AdvanceTaxCalculator;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SaleInvoiceHeadingTest extends TestCase
{
    public function test_invoice_with_gst_and_hs_code_disabled_uses_estimate_heading(): void
    {
        $html = $this->renderInvoice();

        $this->assertStringContainsString('<div class="doc-title">Estimate Invoice</div>', $html);
    }

    public function test_invoice_uses_estimate_heading_when_either_gst_or_hs_code_is_disabled(): void
    {
        $this->assertStringContainsString(
            '<div class="doc-title">Estimate Invoice</div>',
            $this->renderInvoice(['is_gst_invoice' => true, 'enable_hs_code' => false, 'total_gst' => 10])
        );
        $this->assertStringContainsString(
            '<div class="doc-title">Estimate Invoice</div>',
            $this->renderInvoice(['is_gst_invoice' => false, 'enable_hs_code' => true, 'total_gst' => 10])
        );
    }

    public function test_invoice_uses_sales_tax_heading_when_gst_and_hs_code_are_enabled(): void
    {
        $html = $this->renderInvoice(['is_gst_invoice' => true, 'enable_hs_code' => true]);

        $this->assertStringContainsString('<div class="doc-title">Sales Tax Invoice</div>', $html);
    }

    public function test_invoice_displays_advance_tax_calculated_on_subtotal_plus_gst(): void
    {
        $advanceTax = AdvanceTaxCalculator::amount(10000, 1800, 0.5);
        $html = $this->renderInvoice([
            'total_bill_amount' => 10000,
            'total_gst' => 1800,
            'total_adv_tax' => $advanceTax,
            'total_net' => 11859,
        ]);

        $this->assertStringContainsString('59.00', $html);
    }

    private function renderInvoice(array $taxes = []): string
    {
        $sale = new Sale();
        $sale->id = 42;
        $sale->invoice_no = 'SIN-0042';
        $sale->created_at = Carbon::now();
        $sale->sale_date = null;
        $sale->sale_status = 'post';
        $sale->total_bill_amount = $taxes['total_bill_amount'] ?? 100;
        $sale->total_net = $taxes['total_net'] ?? 100;
        $sale->total_amount_Words = 'ONE HUNDRED RUPEES ONLY';
        $sale->is_gst_invoice = $taxes['is_gst_invoice'] ?? false;
        $sale->enable_hs_code = $taxes['enable_hs_code'] ?? false;
        $sale->total_gst = $taxes['total_gst'] ?? 0;
        $sale->total_inc_tax = $taxes['total_inc_tax'] ?? 0;
        $sale->total_adv_tax = $taxes['total_adv_tax'] ?? 0;
        $sale->setRelation('branch', null);
        $sale->setRelation('customer_relation', null);
        $sale->setRelation('items', collect());

        return view('admin_panel.sale.saleinvoice', [
            'sale' => $sale,
            'saleItems' => [],
            'previousBalance' => 0,
            'currentBalance' => 100,
        ])->render();
    }
}
