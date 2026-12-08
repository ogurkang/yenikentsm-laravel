<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CollectionAllocations
{
    public function payments(bool $includeRefunded = false): Builder
    {
        $columns = ['customer_collection_id', 'order_delivery_id', 'amount_cents'];

        return DB::query()->fromSub(DB::table('customer_collection_allocations')->select($columns)->selectRaw('0 AS from_advance')
            ->unionAll(DB::table('customer_advance_allocations')->select($columns)->selectRaw('1 AS from_advance')), 'payment')
            ->when(! $includeRefunded, fn (Builder $query) => $query->whereNotIn('payment.customer_collection_id', PosRefunds::confirmedCollections()));
    }

    /** The caller holds the company lock and inserts the collection in the same transaction. */
    public function allocate(int $company, int $customer, int $collection, int $amount, string $date, ?int $order): void
    {
        $rows = $this->plan($company, $customer, $amount, $date, $order);
        if ($rows === [] && $order !== null) {
            throw ValidationException::withMessages(['order_id' => 'Bu müşteriye ait, tahsilat tarihinde açık satış bakiyesi bulunan bir sipariş seçin.']);
        }

        foreach (array_chunk($rows, 250) as $batch) {
            DB::table('customer_collection_allocations')->insert(array_map(
                static fn (array $row): array => $row + ['customer_collection_id' => $collection], $batch));
        }
    }

    public function availableAdvance(int $company, int $customer, string $date): string
    {
        return (string) $this->advanceSources($company, $customer, $date)->sum(DB::raw('amount_cents - used_cents'));
    }

    /** The caller holds the company lock and records the application in the same transaction. */
    public function applyAdvance(int $company, int $customer, int $application, int $amount, string $date, ?int $order): void
    {
        $targets = $this->plan($company, $customer, $amount, $date, $order);
        if (array_sum(array_column($targets, 'amount_cents')) < $amount) {
            throw ValidationException::withMessages(['advance_amount' => 'Mahsup tutarı seçilen açık satışların kalan borcunu aşamaz.']);
        }

        $position = 0;
        $rows = [];
        foreach ($this->advanceSources($company, $customer, $date)->orderBy('collection_date')->orderBy('id')->cursor() as $source) {
            $available = (int) $source->available_cents;
            while ($available > 0 && isset($targets[$position])) {
                $applied = min($available, $targets[$position]['amount_cents']);
                $rows[] = ['application_id' => $application, 'customer_collection_id' => $source->id,
                    'order_delivery_id' => $targets[$position]['order_delivery_id'], 'amount_cents' => $applied];
                $available -= $applied;
                $targets[$position]['amount_cents'] -= $applied;
                if ($targets[$position]['amount_cents'] === 0) {
                    $position++;
                }
            }
            if (! isset($targets[$position])) {
                break;
            }
        }
        if (isset($targets[$position])) {
            throw ValidationException::withMessages(['advance_amount' => 'Mahsup tutarı kullanılabilir tahsilat avansını aşamaz.']);
        }

        foreach (array_chunk($rows, 200) as $batch) {
            DB::table('customer_advance_allocations')->insert($batch);
        }
    }

    /** @return list<array{order_delivery_id: int, amount_cents: int}> */
    private function plan(int $company, int $customer, int $amount, string $date, ?int $order): array
    {
        if ($amount <= 0) {
            return [];
        }
        $remaining = $amount;
        $rows = [];
        foreach ($this->openSales($company, $customer, $date, $order) as $delivery => $open) {
            $applied = min($remaining, $open);
            $rows[] = ['order_delivery_id' => $delivery, 'amount_cents' => $applied];
            $remaining -= $applied;
            if ($remaining === 0) {
                break;
            }
        }

        return $rows;
    }

    public function unpaidDelivery(int $company, int $customer, int $order, int $delivery, string $date): int
    {
        foreach ($this->openSales($company, $customer, $date, $order) as $id => $open) {
            if ($id === $delivery) {
                return $open;
            }
        }

        return 0;
    }

    /** The caller holds the company lock and records the delivery or credit in the same transaction. */
    public function applyPendingReturnOffsets(int $company, int $customer, int $order, string $date, string $recordedAt, User $actor): void
    {
        $applied = DB::table('order_product_return_offset_applications')->whereColumn('credit_id', 'credit.id')
            ->selectRaw('COALESCE(SUM(amount_cents), 0)');
        $credits = DB::table('order_product_return_credits as credit')->where('credit.offset_order_id', $order)
            ->where('credited_on', '<=', $date)->select('credit.id', 'credit.offset_cents')->selectSub($applied, 'applied_cents')
            ->orderBy('credit.credited_on')->orderBy('credit.id')->cursor();
        foreach ($credits as $credit) {
            $pending = (int) $credit->offset_cents - (int) $credit->applied_cents;
            foreach ($this->plan($company, $customer, $pending, $date, $order) as $allocation) {
                DB::table('order_product_return_offset_applications')->insert($allocation + [
                    'credit_id' => $credit->id, 'applied_on' => $date, 'recorded_at' => $recordedAt,
                    'actor_id' => $actor->id, 'actor_name' => $actor->name,
                ]);
            }
        }
    }

    /** @return iterable<int, int> */
    private function openSales(int $company, int $customer, string $date, ?int $order): iterable
    {
        $cash = $this->payments()->whereColumn('order_delivery_id', 'delivery.id')->selectRaw('COALESCE(SUM(amount_cents), 0)');
        $deposits = DB::table('order_deposit_applications')->whereColumn('order_id', 'delivery.order_id')
            ->selectRaw('COALESCE(SUM(amount_cents), 0)');
        $returns = OrderProductReturnCredits::entries()->whereColumn('original_delivery.id', 'delivery.id')
            ->selectRaw('COALESCE(SUM(credit.amount_cents - credit.payout_cents - credit.offset_cents), 0)');
        $offsets = DB::table('order_product_return_offset_applications')->whereColumn('order_delivery_id', 'delivery.id')
            ->selectRaw('COALESCE(SUM(amount_cents), 0)');
        $reserved = OrderProductPosRefunds::pendingDebts()->whereColumn('pending_delivery.id', 'delivery.id');
        $sales = DB::table('order_deliveries as delivery')->join('orders', 'orders.id', '=', 'delivery.order_id')
            ->where(['orders.company_id' => $company, 'orders.customer_id' => $customer])
            ->where('delivery.delivered_on', '<=', $date)
            ->when($order !== null, fn (Builder $query) => $query->where('orders.id', $order))
            ->select('delivery.id', 'delivery.order_id', 'delivery.gross_cents')->selectSub($cash, 'paid_cents')
            ->selectSub($deposits, 'deposit_cents')->selectSub($returns, 'returned_cents')->selectSub($reserved, 'reserved_cents')->selectSub($offsets, 'product_offset_cents')
            ->orderBy('delivery.delivered_on')->orderBy('delivery.id')->cursor();
        $depositPool = [];
        foreach ($sales as $sale) {
            $available = max(0, (int) $sale->gross_cents - (int) $sale->paid_cents - (int) $sale->returned_cents - (int) $sale->reserved_cents - (int) $sale->product_offset_cents);
            $depositPool[$sale->order_id] ??= (int) $sale->deposit_cents;
            $deposit = min($available, $depositPool[$sale->order_id]);
            $depositPool[$sale->order_id] -= $deposit;
            if ($available > $deposit) {
                yield (int) $sale->id => $available - $deposit;
            }
        }
    }

    private function advanceSources(int $company, int $customer, string $date): Builder
    {
        $used = $this->payments()->whereColumn('customer_collection_id', 'entry.id')->selectRaw('COALESCE(SUM(amount_cents), 0)');
        $entries = DB::table('customer_collections as entry')->where(['company_id' => $company, 'customer_id' => $customer])
            ->where('collection_date', '<=', $date)
            ->whereNotIn('entry.id', PosRefunds::confirmedCollections())->select('entry.id', 'entry.collection_date', 'entry.amount_cents')->selectSub($used, 'used_cents');

        return DB::query()->fromSub($entries, 'source')->whereColumn('amount_cents', '>', 'used_cents')
            ->select('id', 'collection_date')->selectRaw('amount_cents - used_cents AS available_cents');
    }

    public function history(int $company, int $customer, array $collectionIds): Collection
    {
        return $this->payments(includeRefunded: true)->join('customer_collections as collection', 'collection.id', '=', 'payment.customer_collection_id')
            ->join('order_deliveries as delivery', 'delivery.id', '=', 'payment.order_delivery_id')
            ->where(['collection.company_id' => $company, 'collection.customer_id' => $customer])
            ->whereIn('collection.id', $collectionIds)->orderBy('delivery.delivered_on')->orderBy('delivery.id')
            ->get(['payment.customer_collection_id', 'payment.amount_cents', 'payment.from_advance', 'delivery.id as delivery_id', 'delivery.order_id'])
            ->groupBy('customer_collection_id');
    }

    public function advanceHistory(int $company, int $customer, array $applicationIds): Collection
    {
        return DB::table('customer_advance_allocations as allocation')
            ->join('customer_advance_applications as application', 'application.id', '=', 'allocation.application_id')
            ->join('order_deliveries as delivery', 'delivery.id', '=', 'allocation.order_delivery_id')
            ->where(['application.company_id' => $company, 'application.customer_id' => $customer])
            ->whereIn('application.id', $applicationIds)->orderBy('allocation.id')
            ->get(['allocation.application_id', 'allocation.customer_collection_id', 'allocation.amount_cents',
                'delivery.id as delivery_id', 'delivery.order_id'])->groupBy('application_id');
    }
}
