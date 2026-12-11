<?php

namespace Tests\Unit;

use App\Services\AdvanceTaxCalculator;
use PHPUnit\Framework\TestCase;

class AdvanceTaxCalculatorTest extends TestCase
{
    public function test_percentage_advance_tax_uses_subtotal_plus_gst(): void
    {
        $this->assertEquals(59.0, AdvanceTaxCalculator::amount(10000, 1800, 0.5));
    }

    public function test_fixed_advance_tax_amount_is_unchanged(): void
    {
        $this->assertEquals(25.0, AdvanceTaxCalculator::amount(10000, 1800, 25, 'amount'));
    }

    public function test_invoice_line_subtotal_can_be_recovered_from_tax_inclusive_total(): void
    {
        $this->assertEquals(
            10000.0,
            AdvanceTaxCalculator::subtotalFromLineTotal(11759, 18, 1, 0.5)
        );
    }
}
