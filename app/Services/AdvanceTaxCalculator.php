<?php

namespace App\Services;

class AdvanceTaxCalculator
{
    public static function amount(
        float $subtotal,
        float $gstAmount,
        float $taxValue,
        string $taxType = 'percent'
    ): float {
        if ($taxType === 'amount') {
            return $taxValue;
        }

        return ($subtotal + $gstAmount) * ($taxValue / 100);
    }

    public static function subtotalFromLineTotal(
        float $lineTotal,
        float $gstPercent,
        float $withholdingPercent,
        float $advanceTaxPercent
    ): float {
        $gstRate = $gstPercent / 100;
        $withholdingRate = $withholdingPercent / 100;
        $advanceTaxRate = $advanceTaxPercent / 100;
        $factor = 1 + $gstRate - $withholdingRate + ($advanceTaxRate * (1 + $gstRate));

        return $factor > 0 ? $lineTotal / $factor : 0;
    }
}
