<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrderProductPosRefunds
{
    public function __construct(
        private readonly OrderProductReturns $returns,
        private readonly OrderProductReturnCredits $credits,
        private readonly CollectionAllocations $allocations,
        private readonly Treasury $treasury,
    ) {}

    public static function activeReceipt(int $company, int $receipt): Builder
    {
        return DB::table('order_product_pos_refunds')->where(['company_id' => $company, 'customer_pos_receipt_id' => $receipt])
            ->whereNull('cancelled_at');
    }

    public static function ensureLineFree(int $line): void
    {
        if (DB::table('order_product_pos_refunds as pos')
            ->join('order_product_returns as item', 'item.id', '=', 'pos.order_product_return_id')
            ->where('item.order_delivery_line_id', $line)->whereNull('pos.cancelled_at')->whereNull('pos.credit_id')->exists()) {
            throw ValidationException::withMessages(['credit' => 'Bu teslimat kaleminde sağlayıcı teyidi bekleyen bir POS iadesi var. Önce ilgili POS iade işlemini sonuçlandırın.']);
        }
    }

    public static function pendingDebts(): Builder
    {
        return DB::table('order_product_pos_refunds as pending_refund')
            ->join('order_product_returns as pending_item', 'pending_item.id', '=', 'pending_refund.order_product_return_id')
            ->join('order_delivery_lines as pending_line', 'pending_line.id', '=', 'pending_item.order_delivery_line_id')
            ->join('order_deliveries as pending_delivery', 'pending_delivery.id', '=', 'pending_line.order_delivery_id')
            ->whereNull('pending_refund.cancelled_at')->whereNull('pending_refund.credit_id')
            ->selectRaw('COALESCE(SUM(pending_refund.debt_cents), 0)');
    }

    public function eligibleReceipts(int $company, int $delivery, int $amount): Builder
    {
        $allocated = $this->allocations->payments()->where('payment.order_delivery_id', $delivery)
            ->whereColumn('payment.customer_collection_id', 'receipt.customer_collection_id')->selectRaw('COALESCE(SUM(payment.amount_cents), 0)');
        $usedOnDelivery = DB::table('order_product_pos_refunds as refund')
            ->join('order_product_returns as item', 'item.id', '=', 'refund.order_product_return_id')
            ->join('order_delivery_lines as line', 'line.id', '=', 'item.order_delivery_line_id')
            ->where('line.order_delivery_id', $delivery)->whereColumn('refund.customer_pos_receipt_id', 'receipt.id')
            ->whereNull('refund.cancelled_at')->selectRaw('COALESCE(SUM(refund.amount_cents), 0)');
        $usedOnReceipt = DB::table('order_product_pos_refunds as refund')->whereColumn('refund.customer_pos_receipt_id', 'receipt.id')
            ->whereNull('refund.cancelled_at')->selectRaw('COALESCE(SUM(refund.amount_cents), 0)');
        $receipts = DB::table('customer_pos_receipts as receipt')
            ->join('customer_collections as collection', 'collection.id', '=', 'receipt.customer_collection_id')
            ->where('receipt.company_id', $company)
            ->where('collection.collection_date', '<=', now('Europe/Istanbul')->toDateString())
            ->whereNotExists(DB::table('pos_refunds as full_refund')->whereColumn('full_refund.customer_pos_receipt_id', 'receipt.id')
                ->where(fn (Builder $query) => $query->whereNull('decision')->orWhere('decision', 'approved')))
            ->select('receipt.id', 'receipt.transaction_reference', 'receipt.terminal', 'collection.amount_cents')
            ->selectSub($allocated, 'allocated_cents')->selectSub($usedOnDelivery, 'used_delivery_cents')->selectSub($usedOnReceipt, 'used_receipt_cents');

        return DB::query()->fromSub($receipts, 'source')
            ->whereRaw('allocated_cents >= used_delivery_cents + ?', [$amount])
            ->whereRaw('amount_cents >= used_receipt_cents + ?', [$amount]);
    }

    /** @param array{receipt: int, amount: int, payout: int, operation: string, reason: string} $data */
    public function approve(int $company, int $customer, int $order, int $returnId, array $data, User $actor, bool $owner): void
    {
        DB::transaction(function () use ($company, $customer, $order, $returnId, $data, $actor, $owner): void {
            $this->lockCompany($company);
            $entry = $this->item($company, $customer, $order, $returnId);
            $debt = $data['amount'] - $data['payout'];
            $previous = DB::table('order_product_pos_refunds')->where(['company_id' => $company, 'operation_id' => $data['operation']])->first();
            if ($previous !== null) {
                if ((int) $previous->order_product_return_id === $returnId && (int) $previous->customer_pos_receipt_id === $data['receipt']
                    && (int) $previous->amount_cents === $data['payout'] && (int) $previous->debt_cents === $debt
                    && $previous->reason === $data['reason'] && (int) $previous->approved_by === (int) $actor->id) {
                    return;
                }
                throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş.']);
            }
            if ($entry->decision !== 'approved' || DB::table('order_product_return_credits')->where('order_product_return_id', $returnId)->exists()) {
                throw ValidationException::withMessages(['pos_receipt' => 'Fiziksel iade onaylanmış ve mali işlem açık olmalıdır.']);
            }
            if (! $owner && (int) $entry->requested_by === (int) $actor->id) {
                throw new PermissionDenied(false, 'Kendi ürün iade talebinizin POS iadesini onaylayamazsınız. Talebi başka bir yöneticiye bildirin.');
            }
            self::ensureLineFree((int) $entry->order_delivery_line_id);
            $date = now('Europe/Istanbul')->toDateString();
            $quote = $this->credits->quote($company, $customer, $order, $entry, $date);
            if ($data['payout'] <= 0 || $quote['amount'] !== $data['amount'] || $quote['payout'] !== $data['payout']
                || ! $this->eligibleReceipts($company, (int) $entry->delivery_id, $data['payout'])->where('id', $data['receipt'])->exists()) {
                throw ValidationException::withMessages(['pos_receipt' => 'Tutar değişti veya seçilen POS tahsilatı, iadenin karta dönecek kısmını karşılamıyor.']);
            }

            DB::table('order_product_pos_refunds')->insert([
                'company_id' => $company, 'order_product_return_id' => $returnId, 'customer_pos_receipt_id' => $data['receipt'],
                'amount_cents' => $data['payout'], 'debt_cents' => $debt, 'operation_id' => $data['operation'], 'reason' => $data['reason'],
                'approved_by' => $actor->id, 'approver_name' => $actor->name, 'approved_at' => $this->timestamp(),
            ]);
        }, attempts: 3);
    }

    public function confirm(int $company, int $customer, int $order, int $returnId, int $id, string $date, string $reference, User $actor): void
    {
        DB::transaction(function () use ($company, $customer, $order, $returnId, $id, $date, $reference, $actor): void {
            $this->lockCompany($company);
            $this->item($company, $customer, $order, $returnId);
            $query = DB::table('order_product_pos_refunds')->where(['company_id' => $company, 'order_product_return_id' => $returnId, 'id' => $id]);
            $entry = $query->first();
            abort_if($entry === null, 404);
            if ($entry->credit_id !== null) {
                $credit = DB::table('order_product_return_credits')->find($entry->credit_id);
                if ($credit->credited_on === $date && $entry->provider_reference === $reference && (int) $credit->actor_id === (int) $actor->id) {
                    return;
                }
                throw ValidationException::withMessages(['provider_reference' => 'Bu iade için sağlayıcı teyidi zaten kaydedildi.']);
            }
            if ($entry->cancelled_at !== null) {
                throw ValidationException::withMessages(['provider_reference' => 'İptal edilen onay için sağlayıcı teyidi işlenemez.']);
            }

            $settlement = DB::table('pos_settlements')->where('customer_pos_receipt_id', $entry->customer_pos_receipt_id)->first();
            if ($date < Carbon::parse($entry->approved_at, 'UTC')->setTimezone('Europe/Istanbul')->toDateString()) {
                throw ValidationException::withMessages(['confirmed_on' => 'Sağlayıcı teyidi onay tarihinden önce olamaz.']);
            }
            if ($settlement !== null && $date < $settlement->settled_on) {
                throw ValidationException::withMessages(['confirmed_on' => 'Teyit tarihi kayıtlı banka geçişinden önce. Sağlayıcı ve banka kayıtlarını finans sorumlusuna iletin.']);
            }
            if (self::referenceUsed($company, $reference)) {
                throw ValidationException::withMessages(['provider_reference' => 'Bu sağlayıcı referansı daha önce kullanıldı.']);
            }
            if ($settlement === null) {
                $this->treasury->ensureOpen($company, $date);
            } else {
                $this->treasury->ensureAccountOpen($company, (int) $settlement->bank_account_id, $date);
            }

            $credit = DB::table('order_product_return_credits')->insertGetId([
                'order_product_return_id' => $returnId, 'amount_cents' => (int) $entry->amount_cents + (int) $entry->debt_cents, 'payout_cents' => $entry->amount_cents,
                'payout_account_id' => $settlement?->bank_account_id, 'payout_reference' => $reference,
                'credited_on' => $date, 'reason' => $entry->reason, 'actor_id' => $actor->id,
                'actor_name' => $actor->name, 'recorded_at' => $this->timestamp(),
            ]);
            $query->update(['credit_id' => $credit, 'provider_reference' => $reference]);
        }, attempts: 3);
    }

    public function cancel(int $company, int $customer, int $order, int $returnId, int $id, string $reason, User $actor): void
    {
        DB::transaction(function () use ($company, $customer, $order, $returnId, $id, $reason, $actor): void {
            $this->lockCompany($company);
            $this->item($company, $customer, $order, $returnId);
            $query = DB::table('order_product_pos_refunds')->where(['company_id' => $company, 'order_product_return_id' => $returnId, 'id' => $id]);
            $entry = $query->first();
            abort_if($entry === null, 404);
            if ($entry->cancelled_at !== null && (int) $entry->cancelled_by === (int) $actor->id && $entry->cancellation_reason === $reason) {
                return;
            }
            if ($entry->credit_id !== null || $entry->cancelled_at !== null) {
                throw ValidationException::withMessages(['cancellation_reason' => 'Yalnız teyit bekleyen POS iade onayı iptal edilebilir.']);
            }

            $query->update(['cancelled_at' => $this->timestamp(), 'cancelled_by' => $actor->id, 'canceller_name' => $actor->name, 'cancellation_reason' => $reason]);
        }, attempts: 3);
    }

    public static function referenceUsed(int $company, string $reference): bool
    {
        return DB::table('order_product_pos_refunds')->where(['company_id' => $company, 'provider_reference' => $reference])->exists()
            || DB::table('pos_refunds')->where(['company_id' => $company, 'provider_reference' => $reference])->exists();
    }

    private function item(int $company, int $customer, int $order, int $returnId): object
    {
        $entry = $this->returns->history($company, $order)->join('orders', 'orders.id', '=', 'delivery.order_id')
            ->where('orders.customer_id', $customer)->where('product_return.id', $returnId)
            ->first(['product_return.*', 'line.quantity as delivered_quantity', 'line.gross_cents as line_gross_cents', 'delivery.id as delivery_id']);
        abort_if($entry === null, 404);

        return $entry;
    }

    private function lockCompany(int $company): void
    {
        DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
    }

    private function timestamp(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }
}
