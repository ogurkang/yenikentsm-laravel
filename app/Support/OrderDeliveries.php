<?php

namespace App\Support;

use App\Models\User;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderDeliveries
{
    public function __construct(
        private readonly Orders $orders,
        private readonly StockLedger $stock,
        private readonly Treasury $treasury,
        private readonly CollectionAllocations $allocations,
    ) {}

    public function lines(int $order): Builder
    {
        $delivered = DB::table('order_delivery_lines')->whereColumn('order_line_id', 'order_lines.id')
            ->selectRaw('COALESCE(SUM(quantity), 0)');

        return DB::table('order_lines')->where('order_id', $order)->select('order_lines.*')->selectSub($delivered, 'delivered_quantity');
    }

    public function history(int $order): Builder
    {
        return DB::table('order_deliveries as delivery')->join('warehouses as warehouse', 'warehouse.id', '=', 'delivery.warehouse_id')
            ->where('delivery.order_id', $order)->select('delivery.*', 'delivery.id as delivery_id', 'warehouse.name as warehouse_name');
    }

    private function pendingLines(int $company): Builder
    {
        $delivered = DB::table('order_delivery_lines')->whereColumn('order_line_id', 'line.id')->selectRaw('COALESCE(SUM(quantity), 0)');
        $lines = DB::table('orders')->join('order_lines as line', 'line.order_id', '=', 'orders.id')
            ->where('orders.company_id', $company)->where('orders.status', 'accepted')
            ->select('line.product_id', 'line.quantity', 'line.order_id', 'orders.customer_id')->selectSub($delivered, 'delivered');

        return DB::query()->fromSub($lines, 'demand')->whereColumn('demand.quantity', '>', 'demand.delivered');
    }

    public function pendingOrders(int $company, int $product): Builder
    {
        return $this->pendingLines($company)->where('demand.product_id', $product)
            ->join('customers', 'customers.id', '=', 'demand.customer_id')->where('customers.company_id', $company)
            ->select('demand.order_id', 'demand.customer_id', 'customers.name')
            ->selectRaw('demand.quantity - demand.delivered AS pending_quantity')->orderBy('demand.order_id');
    }

    public function pendingDemand(int $company, string $search): Builder
    {
        $query = $this->pendingLines($company)->join('products as product', 'product.id', '=', 'demand.product_id')
            ->where('product.company_id', $company)
            ->groupBy('product.id', 'product.name')->select('product.id', 'product.name')
            ->selectRaw('SUM(demand.quantity - demand.delivered) AS pending_quantity');
        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("product.name LIKE ? ESCAPE '!'", [$pattern]);
        }

        return $query->orderBy('product.name')->orderBy('product.id');
    }

    /** @param array{operation: string, warehouse_id: int, note: ?string, quantities: array<int, int>} $data */
    public function deliver(int $company, int $customer, int $order, array $data, User $actor): void
    {
        $operation = strtolower($data['operation']);
        $quantities = $data['quantities'];
        ksort($quantities);
        $hash = hash('sha256', json_encode([$order, $actor->id, $data['warehouse_id'], $data['note'], $quantities], JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($company, $customer, $order, $data, $actor, $operation, $quantities, $hash): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = $this->orders->forCustomer($company, $customer)->where('id', $order)->first();
            abort_if($entry === null, 404);
            $previous = DB::table('order_deliveries')->where(['company_id' => $company, 'operation_id' => $operation])->value('request_hash');
            if ($previous !== null) {
                if ($previous !== $hash) {
                    throw ValidationException::withMessages(['operation' => 'Bu teslimat formu farklı bilgilerle kaydedilmiş. Sayfayı yenileyin.']);
                }

                return;
            }
            if ($entry->status !== 'accepted' || $quantities === []) {
                throw ValidationException::withMessages(['quantities' => 'Teslimat için açık bir sipariş ve en az bir ürün adedi gerekli.']);
            }
            if (! DB::table('warehouses')->where(['company_id' => $company, 'id' => $data['warehouse_id']])->exists()) {
                throw ValidationException::withMessages(['warehouse_id' => 'Bu firmaya ait bir depo seçin.']);
            }

            $now = now('Europe/Istanbul');
            $date = $now->toDateString();
            $recordedAt = $now->copy()->utc()->format('Y-m-d H:i:s.u');
            $this->treasury->ensureOpen($company, $date);
            $lines = $this->lines($order)->orderBy('id')->get()->keyBy('id');
            $net = $gross = 0;
            $cost = BigDecimal::zero();
            $rows = [];
            foreach ($quantities as $id => $quantity) {
                $line = $lines->get($id);
                if ($line === null || $quantity < 1 || $quantity > (int) $line->quantity - (int) $line->delivered_quantity) {
                    throw ValidationException::withMessages(['quantities.'.$id => 'Teslim adedi siparişteki bekleyen adedi aşamaz.']);
                }

                [$lineNet, $lineGross] = $this->deliveredAmounts($line, $quantity);
                try {
                    $movement = $this->stock->record($company, $data['warehouse_id'], (int) $line->product_id, (string) Str::uuid(), $quantity);
                } catch (DomainException) {
                    throw ValidationException::withMessages(['quantities.'.$id => $line->product_name.' için seçilen depoda yeterli stok yok.']);
                }
                $net += $lineNet;
                $gross += $lineGross;
                $cost = $cost->plus($movement['cost']);
                $rows[] = ['order_line_id' => $id, 'stock_movement_id' => $movement['id'], 'quantity' => $quantity,
                    'net_cents' => $lineNet, 'gross_cents' => $lineGross];
            }

            $delivery = DB::table('order_deliveries')->insertGetId([
                'company_id' => $company, 'order_id' => $order, 'warehouse_id' => $data['warehouse_id'],
                'operation_id' => $operation, 'request_hash' => $hash, 'delivered_on' => $date,
                'net_cents' => $net, 'gross_cents' => $gross, 'cost' => (string) $cost->toScale(6),
                'actor_id' => $actor->id, 'actor_name' => $actor->name, 'note' => $data['note'], 'recorded_at' => $recordedAt,
            ]);
            DB::table('order_delivery_lines')->insert(array_map(static fn (array $line): array => $line + ['order_delivery_id' => $delivery], $rows));
            if ($lines->every(static fn (object $line): bool => (int) $line->delivered_quantity + ($quantities[$line->id] ?? 0) === (int) $line->quantity)) {
                DB::table('orders')->where('id', $order)->update(['status' => 'delivered', 'delivery_status' => 'delivered']);
            } else {
                DB::table('orders')->where('id', $order)->update(['delivery_status' => 'out_for_delivery']);
            }
            $this->orders->applyDeposit($company, $customer, $order, $date, $recordedAt, $actor, delivery: $delivery);
            $this->allocations->applyPendingReturnOffsets($company, $customer, $order, $date, $recordedAt, $actor);
        }, attempts: 3);
    }

    /** @return array{int, int} */
    private function deliveredAmounts(object $line, int $quantity): array
    {
        $amount = DB::table('product_prices')->where('id', $line->product_price_id)->value('amount');
        $bands = DB::table('product_price_bands')->where('product_price_id', $line->product_price_id)
            ->orderBy('starts_at')->pluck('amount', 'starts_at')->all();
        $previous = (int) $line->delivered_quantity;
        $next = $previous + $quantity;
        $oldNet = BigDecimal::of(QuantityPricing::total($previous, (string) $amount, $bands))->multipliedBy(100)->toInt();
        $newNet = $next === (int) $line->quantity ? (int) $line->net_cents
            : BigDecimal::of(QuantityPricing::total($next, (string) $amount, $bands))->multipliedBy(100)->toInt();
        $newGross = $next === (int) $line->quantity ? (int) $line->gross_cents : Orders::grossCents($newNet, (string) $line->vat_rate);

        return [$newNet - $oldNet, $newGross - Orders::grossCents($oldNet, (string) $line->vat_rate)];
    }
}
