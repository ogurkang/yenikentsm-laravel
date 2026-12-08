<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

final class QuantityPricing
{
    public const AMOUNT_PATTERN = '[0-9]{1,10}(?:[.,][0-9]{1,2})?';

    /** @return array<int, string> */
    public static function bands(?string $input): array
    {
        $bands = [];
        $previous = 1;
        $pattern = '/^([1-9][0-9]{0,8})\s*=\s*('.self::AMOUNT_PATTERN.')$/D';

        foreach (preg_split('/\R/', $input ?? '') as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            if (! preg_match($pattern, trim($line), $match) || (int) $match[1] <= $previous || count($bands) >= 20) {
                throw ValidationException::withMessages(['bands' => 'Kademe satırı '.($index + 1).' geçersiz. Artan adetlerle «11 = 90,00» biçimini kullanın. En fazla 20 kademe eklenebilir.']);
            }

            $previous = (int) $match[1];
            $bands[$previous] = self::amount($match[2]);
        }

        return $bands;
    }

    public static function amount(string $amount): string
    {
        return (string) BigDecimal::of(str_replace(',', '.', $amount))->toScale(2);
    }

    /** @param array<int, string> $bands Ascending starting quantities and unit prices */
    public static function total(int $quantity, string $baseAmount, array $bands): string
    {
        $total = BigDecimal::zero()->toScale(2);
        $start = 1;
        $amount = BigDecimal::of($baseAmount);

        foreach ($bands as $nextStart => $nextAmount) {
            if ($nextStart > $quantity) {
                break;
            }

            $total = $total->plus($amount->multipliedBy($nextStart - $start));
            $start = $nextStart;
            $amount = BigDecimal::of($nextAmount);
        }

        return (string) $total->plus($amount->multipliedBy(max(0, $quantity - $start + 1)))->toScale(2);
    }
}
