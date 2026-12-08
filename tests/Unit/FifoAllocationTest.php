<?php

namespace Tests\Unit;

use App\Support\FifoAllocation;
use DomainException;
use PHPUnit\Framework\TestCase;

class FifoAllocationTest extends TestCase
{
    public function test_oldest_layers_are_consumed_with_exact_costs(): void
    {
        $result = FifoAllocation::consume(7, [
            ['id' => 1, 'remaining' => 5, 'unit_cost' => '10.00'],
            ['id' => 2, 'remaining' => 5, 'unit_cost' => '12.00'],
        ]);

        $this->assertSame('74.00', $result['cost']);
        $this->assertSame([
            ['layer_id' => 1, 'quantity' => 5, 'unit_cost' => '10.00'],
            ['layer_id' => 2, 'quantity' => 2, 'unit_cost' => '12.00'],
        ], $result['lines']);
        $this->assertSame('0.30', FifoAllocation::consume(3, [
            ['id' => 3, 'remaining' => 3, 'unit_cost' => '0.10'],
        ])['cost']);
    }

    public function test_insufficient_stock_cannot_produce_a_partial_allocation(): void
    {
        $this->expectException(DomainException::class);
        FifoAllocation::consume(4, [['id' => 1, 'remaining' => 3, 'unit_cost' => '10.00']]);
    }
}
