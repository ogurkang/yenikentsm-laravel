<?php

namespace Tests\Unit;

use App\Support\QuantityPricing;
use PHPUnit\Framework\TestCase;

class QuantityPricingTest extends TestCase
{
    public function test_each_quantity_band_uses_its_own_price(): void
    {
        $bands = QuantityPricing::bands("11 = 90,00\n21 = 80");

        $this->assertSame('1000.00', QuantityPricing::total(10, '100', $bands));
        $this->assertSame('1090.00', QuantityPricing::total(11, '100', $bands));
        $this->assertSame('2300.00', QuantityPricing::total(25, '100', $bands));
        $this->assertSame('0.30', QuantityPricing::total(3, '0.10', []));
    }
}
