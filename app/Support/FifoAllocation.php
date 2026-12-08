<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use DomainException;
use InvalidArgumentException;

final class FifoAllocation
{
    /**
     * @param  iterable<array{id: int, remaining: int, unit_cost: string}>  $layers  Oldest first.
     * @return array{cost: string, lines: list<array{layer_id: int, quantity: int, unit_cost: string}>}
     */
    public static function consume(int $quantity, iterable $layers): array
    {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Stock quantity must be positive.');
        }

        $remaining = $quantity;
        $cost = BigDecimal::zero();
        $lines = [];

        foreach ($layers as $layer) {
            if ($layer['remaining'] < 0) {
                throw new InvalidArgumentException('Layer quantity cannot be negative.');
            }
            if ($layer['remaining'] === 0) {
                continue;
            }

            $taken = min($remaining, $layer['remaining']);
            $unitCost = BigDecimal::of($layer['unit_cost']);
            if ($unitCost->isNegative()) {
                throw new InvalidArgumentException('Layer cost cannot be negative.');
            }
            $cost = $cost->plus($unitCost->multipliedBy($taken));
            $lines[] = ['layer_id' => $layer['id'], 'quantity' => $taken, 'unit_cost' => $layer['unit_cost']];
            $remaining -= $taken;
            if ($remaining === 0) {
                return ['cost' => (string) $cost, 'lines' => $lines];
            }
        }

        throw new DomainException('Insufficient stock for FIFO allocation.');
    }
}
