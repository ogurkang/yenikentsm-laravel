<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrderProductReturnCredits
{
    public function __construct(
        private readonly OrderProductReturns $returns,
        private readonly CollectionAllocations $allocations,
        private readonly Treasury $treasury,
        private readonly Orders $orders,
    ) {}

    public static function entries(): Builder
    {
        return DB::table('order_product_return_credits as credit')
            ->join('order_product_returns as product_return', 'product_return.id', '=', 'credit.order_product_return_id')
            ->join('order_delivery_lines as returned_line', 'returned_line.id', '=', 'product_return.order_delivery_line_id')
            ->join('order_deliveries as original_delivery', 'original_delivery.id', '=', 'returned_line.order_delivery_id');
    }

    public function amount(object $entry): int
    {
        $previous = (int) self::entries()->where('returned_line.id', $entry->order_delivery_line_id)->sum('product_return.quantity');
        $proportional = static fn (int $quantity): int => BigDecimal::of((string) $entry->line_gross_cents)
            ->multipliedBy($quantity)->dividedBy((int) $entry->delivered_quantity, 0, RoundingMode::HalfUp)->toInt();

        return $proportional($previous + (int) $entry->quantity) - $proportional($previous);
    }

    /** @return array{amount: int, payout: int, payable: bool} */
    public function quote(int $company, int $customer, int $order, object $entry, string $date): array
    {
        $amount = $this->amount($entry);
        $delivery = (int) $entry->delivery_id;
        $unpaid = $this->allocations->unpaidDelivery($company, $customer, $order, $delivery, $date);
        $payout = max(0, $amount - $unpaid);

        return ['amount' => $amount, 'payout' => $payout,
            'payable' => $payout > 0 && $payout <= $this->directPaymentsRemaining($company, $delivery, $date)];
    }

    private function directPaymentsRemaining(int $company, int $delivery, string $date): int
    {
        $paid = $this->allocations->payments()
            ->join('customer_collections as collection', 'collection.id', '=', 'payment.customer_collection_id')
            ->join('treasury_accounts as fund', 'fund.id', '=', 'collection.account_id')
            ->where(['collection.company_id' => $company, 'payment.order_delivery_id' => $delivery])
            ->whereIn('fund.method', ['cash', 'bank'])->where('collection.collection_date', '<=', $date)
            ->sum('payment.amount_cents');
        $paidOut = self::entries()->where('original_delivery.id', $delivery)
            ->whereNotExists(DB::table('order_product_pos_refunds')->whereColumn('credit_id', 'credit.id'))
            ->sum(DB::raw('credit.payout_cents + credit.offset_cents'));

        return max(0, (int) $paid - (int) $paidOut);
    }

    public function offsetTargets(int $company, int $customer, int $sourceOrder, int $amount): Builder
    {
        $targets = $this->orders->withBalance($company, $customer)
            ->where('orders.id', '>', $sourceOrder)->whereIn('orders.status', Orders::OFFSET_STATUSES);
        $committed = 'offset_cents + product_offset_cents + collected_cents + returned_cents + reserved_return_cents';

        return DB::query()->fromSub($targets, 'target')
            ->whereRaw("total_cents >= $committed + ?", [$amount])
            ->select('target.*')->selectRaw("total_cents - ($committed) AS remaining_cents");
    }

    /**
     * @param  array{amount: int, account: int, reference: string}|null  $payout
     * @param  array{amount: int, order: int}|null  $offset
     */
    public function record(int $company, int $customer, int $order, int $returnId, int $expected, string $reason, User $actor, bool $owner, ?array $payout = null, ?array $offset = null): void
    {
        DB::transaction(function () use ($company, $customer, $order, $returnId, $expected, $reason, $actor, $owner, $payout, $offset): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = $this->returns->history($company, $order)
                ->join('orders', 'orders.id', '=', 'delivery.order_id')
                ->where('orders.customer_id', $customer)->where('product_return.id', $returnId)
                ->first(['product_return.*', 'line.quantity as delivered_quantity', 'line.gross_cents as line_gross_cents', 'delivery.id as delivery_id']);
            abort_if($entry === null, 404);

            $previous = DB::table('order_product_return_credits')->where('order_product_return_id', $returnId)->first();
            if ($previous !== null) {
                if ((int) $previous->actor_id === (int) $actor->id && (int) $previous->amount_cents === $expected && $previous->reason === $reason
                    && (int) $previous->payout_cents === ($payout['amount'] ?? 0)
                    && (int) $previous->payout_account_id === ($payout['account'] ?? 0)
                    && $previous->payout_reference === ($payout['reference'] ?? null)
                    && (int) $previous->offset_order_id === ($offset['order'] ?? 0) && (int) $previous->offset_cents === ($offset['amount'] ?? 0)) {
                    return;
                }
                throw ValidationException::withMessages(['credit' => 'Bu ürün iadesinin mali işlemi zaten kaydedildi.']);
            }
            if ($entry->decision !== 'approved') {
                throw ValidationException::withMessages(['credit' => 'Cari mahsup için ürün iadesinin önce onaylanması gerekir.']);
            }
            if (! $owner && (int) $entry->requested_by === (int) $actor->id) {
                throw new PermissionDenied(false, 'Kendi ürün iade talebinizin cari mahsubunu onaylayamazsınız. Talebi başka bir yetkili yöneticiye bildirin.');
            }
            OrderProductPosRefunds::ensureLineFree((int) $entry->order_delivery_line_id);

            $date = now('Europe/Istanbul')->toDateString();
            $quote = $this->quote($company, $customer, $order, $entry, $date);
            if ($quote['amount'] <= 0 || $quote['amount'] !== $expected) {
                throw ValidationException::withMessages(['credit' => 'İade tutarı değişti veya sıfır. Siparişin iade geçmişindeki güncel tutarı kontrol edin.']);
            }
            $this->treasury->ensureOpen($company, $date);
            if ($payout === null && $offset === null && $quote['payout'] > 0) {
                throw ValidationException::withMessages(['credit' => 'İade tutarı kaynak teslimatın açık borcunu aşıyor. Ödenmiş kısım için finans sorumlusuna bildirin.']);
            }
            if ($payout !== null) {
                if (! $quote['payable'] || $quote['payout'] !== $payout['amount']) {
                    throw ValidationException::withMessages(['credit' => 'Ödeme tutarı değişti veya teslimatta yeterli nakit/banka tahsilatı yok. Güncel iade kaydını kontrol edin.']);
                }
                if (! $this->treasury->accounts($company)->where('id', $payout['account'])->whereIn('method', ['cash', 'bank'])->exists()) {
                    throw ValidationException::withMessages(['payout_account' => 'Bu firmaya ait bir kasa veya banka hesabı seçin.']);
                }
                $this->treasury->ensureAccountOpen($company, $payout['account'], $date);
            }
            if ($offset !== null) {
                if ($payout !== null || ! $quote['payable'] || $quote['payout'] !== $offset['amount']) {
                    throw ValidationException::withMessages(['credit' => 'Mahsup tutarı değişti veya kaynak teslimatta yeterli kullanılabilir nakit/banka tahsilatı yok. Güncel iade tutarını kontrol edin.']);
                }
                if (! $this->offsetTargets($company, $customer, $order, $offset['amount'])->where('id', $offset['order'])->exists()) {
                    throw ValidationException::withMessages(['offset_order' => 'Bu müşterinin mahsup tutarını karşılayan daha yeni bir siparişini seçin.']);
                }
            }

            $recordedAt = now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('order_product_return_credits')->insert([
                'order_product_return_id' => $returnId, 'amount_cents' => $quote['amount'], 'credited_on' => $date,
                'payout_cents' => $payout['amount'] ?? 0, 'payout_account_id' => $payout['account'] ?? null,
                'payout_reference' => $payout['reference'] ?? null,
                'offset_order_id' => $offset['order'] ?? null, 'offset_cents' => $offset['amount'] ?? 0,
                'reason' => $reason, 'actor_id' => $actor->id, 'actor_name' => $actor->name,
                'recorded_at' => $recordedAt,
            ]);
            if ($offset !== null) {
                $this->allocations->applyPendingReturnOffsets($company, $customer, $offset['order'], $date, $recordedAt, $actor);
            }
        }, attempts: 3);
    }
}
