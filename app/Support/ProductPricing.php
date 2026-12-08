<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ProductPricing
{
    public const DEFAULT_PRIORITY = ['customer', 'group', 'channel', 'general'];

    /**
     * The caller supplies the authorized company and the customer group captured at order time.
     *
     * @return array{price_id: int, source: string, subtotal: string}|null
     */
    public function quote(
        int $company,
        int $product,
        ?int $customer,
        ?string $customerGroup,
        string $channel,
        int $quantity,
        DateTimeInterface $effectiveAt,
    ): ?array {
        if ($quantity < 1 || ! in_array($channel, ['retail', 'wholesale'], true)) {
            throw new InvalidArgumentException('Invalid quantity or price channel.');
        }

        if ($customer !== null && ! DB::table('customers')->where('company_id', $company)->where('id', $customer)->exists()) {
            return null;
        }

        $timestamp = DateTimeImmutable::createFromInterface($effectiveAt)
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $priority = DB::table('company_price_priorities')->where('company_id', $company)
            ->where('effective_at', '<=', $timestamp)->orderByDesc('effective_at')->orderByDesc('id')->value('priority');
        $sources = $priority === null ? self::DEFAULT_PRIORITY : json_decode($priority, true, flags: JSON_THROW_ON_ERROR);
        $prices = DB::table('product_prices')->where('company_id', $company)->where('product_id', $product)
            ->where('effective_at', '<=', $timestamp)->orderByDesc('effective_at')->orderByDesc('id');

        foreach ($sources as $source) {
            if (($source === 'customer' && $customer === null) || ($source === 'group' && ($customer === null || $customerGroup === null || $customerGroup === ''))) {
                continue;
            }

            $price = (clone $prices)->where('price_type', $source === 'channel' ? $channel : 'general')
                ->where('customer_id', $source === 'customer' ? $customer : null)
                ->where('group_name', $source === 'group' ? $customerGroup : null)
                ->first(['id', 'amount']);

            if ($price !== null) {
                $bands = DB::table('product_price_bands')->where('product_price_id', $price->id)
                    ->orderBy('starts_at')->pluck('amount', 'starts_at')->all();

                return [
                    'price_id' => (int) $price->id,
                    'source' => $source,
                    'subtotal' => QuantityPricing::total($quantity, (string) $price->amount, $bands),
                ];
            }
        }

        return null;
    }
}
