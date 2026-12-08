<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class StockThresholds
{
    public function __construct(private readonly StockLedger $ledger) {}

    public function configured(int $company, ?int $warehouse = null): Builder
    {
        $products = DB::table('products as product')->where('product.company_id', $company);
        $thresholdColumn = 'product.critical_stock_threshold';
        if ($warehouse !== null) {
            $products->join('warehouse_stock_thresholds as limits', function (JoinClause $join) use ($warehouse): void {
                $join->on('limits.company_id', '=', 'product.company_id')
                    ->on('limits.product_id', '=', 'product.id')->where('limits.warehouse_id', $warehouse);
            });
            $thresholdColumn = 'limits.threshold';
        }

        return $products->whereNotNull($thresholdColumn)
            ->leftJoinSub($this->ledger->balances($company, $warehouse), 'balance', 'balance.product_id', '=', 'product.id')
            ->select(['product.id', 'product.name', $thresholdColumn.' as threshold'])
            ->selectRaw('COALESCE(balance.available_quantity, 0) AS available_quantity')
            ->selectRaw("CASE WHEN COALESCE(balance.available_quantity, 0) <= {$thresholdColumn} THEN 1 ELSE 0 END AS is_critical");
    }

    public function alertCount(int $company, ?int $warehouse = null): int
    {
        return DB::query()->fromSub($this->configured($company, $warehouse), 'thresholds')->where('is_critical', 1)->count();
    }

    public function update(int $company, ?int $warehouse, int $product, ?int $threshold, User $actor): void
    {
        DB::transaction(function () use ($company, $warehouse, $product, $threshold, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $productRow = DB::table('products')->where('company_id', $company)->where('id', $product);
            $warehouseKey = ['company_id' => $company, 'warehouse_id' => $warehouse, 'product_id' => $product];
            $warehouseRow = DB::table('warehouse_stock_thresholds')->where($warehouseKey);
            $previous = $warehouse === null ? $productRow->value('critical_stock_threshold') : $warehouseRow->value('threshold');
            if (($previous === null ? null : (int) $previous) === $threshold) {
                return;
            }
            if ($warehouse === null) {
                $productRow->update(['critical_stock_threshold' => $threshold]);
            } elseif ($threshold === null) {
                $warehouseRow->delete();
            } else {
                DB::table('warehouse_stock_thresholds')->upsert($warehouseKey + ['threshold' => $threshold],
                    ['company_id', 'warehouse_id', 'product_id'], ['threshold']);
            }

            DB::table('stock_threshold_history')->insert($warehouseKey + [
                'previous_threshold' => $previous, 'new_threshold' => $threshold, 'actor_id' => $actor->getKey(),
                'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }
}
