<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PosSettlements
{
    public function __construct(private readonly Treasury $treasury) {}

    public function receipts(int $company): Builder
    {
        $beforeSettlement = DB::table('order_product_pos_refunds as refund')
            ->join('order_product_return_credits as credit', 'credit.id', '=', 'refund.credit_id')
            ->where('refund.company_id', $company)->whereNull('credit.payout_account_id')->groupBy('refund.customer_pos_receipt_id')
            ->select('refund.customer_pos_receipt_id')->selectRaw('SUM(credit.payout_cents) AS amount_cents, MAX(credit.credited_on) AS last_confirmed_on');

        return DB::table('customer_pos_receipts as pos')
            ->join('customer_collections as entry', 'entry.id', '=', 'pos.customer_collection_id')
            ->join('customers as customer', 'customer.id', '=', 'entry.customer_id')
            ->leftJoin('pos_settlements as settlement', 'settlement.customer_pos_receipt_id', '=', 'pos.id')
            ->leftJoinSub($beforeSettlement, 'pre_refund', 'pre_refund.customer_pos_receipt_id', '=', 'pos.id')
            ->leftJoin('treasury_accounts as bank', 'bank.id', '=', 'settlement.bank_account_id')
            ->where('pos.company_id', $company)
            ->select('pos.*', 'pos.id as receipt_id', 'entry.amount_cents', 'entry.collection_date', 'entry.actor_name', 'entry.recorded_at',
                'customer.name as customer_name', 'settlement.settled_on', 'settlement.net_cents', 'settlement.commission_cents',
                'settlement.reference as settlement_reference', 'settlement.actor_name as settler_name', 'settlement.recorded_at as settled_at',
                'bank.name as bank_name', 'pre_refund.last_confirmed_on as last_pre_settlement_refund_on')
            ->selectRaw('COALESCE(pre_refund.amount_cents, 0) AS pre_settlement_refund_cents,
                entry.amount_cents - COALESCE(pre_refund.amount_cents, 0) AS remaining_cents')
            ->selectSub(DB::table('pos_refunds')->whereColumn('customer_pos_receipt_id', 'pos.id')
                ->whereNotNull('confirmed_on')->select('confirmed_on'), 'refunded_on');
    }

    public function pending(Builder $receipts): Builder
    {
        return $receipts->whereNull('settlement.id')->whereNotIn('entry.id', PosRefunds::confirmedCollections())
            ->whereRaw('entry.amount_cents > COALESCE(pre_refund.amount_cents, 0)');
    }

    public function pendingCents(Builder $pending): string
    {
        return (string) DB::query()->fromSub($pending, 'pending_pos')->sum('remaining_cents');
    }

    /** @param array{bank_account_id: int, settled_on: string, commission_cents: int, reference: ?string} $data */
    public function settle(int $company, int $receipt, array $data, User $actor): void
    {
        DB::transaction(function () use ($company, $receipt, $data, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = $this->receipts($company)->where('pos.id', $receipt)->first();
            abort_if($entry === null, 404);
            $existing = DB::table('pos_settlements')->where('customer_pos_receipt_id', $receipt)->first();
            if ($existing !== null) {
                if ((int) $existing->actor_id !== (int) $actor->id || (int) $existing->bank_account_id !== $data['bank_account_id']
                    || (int) $existing->commission_cents !== $data['commission_cents'] || $existing->settled_on !== $data['settled_on']
                    || $existing->reference !== $data['reference']) {
                    throw ValidationException::withMessages(['receipt' => 'Bu POS işlemi için banka geçişi zaten kaydedildi.']);
                }

                return;
            }

            if ($entry->refunded_on !== null || (int) $entry->remaining_cents === 0) {
                throw ValidationException::withMessages(['receipt' => 'İadesi kesinleşen tahsilat için banka geçişi kaydedilemez.']);
            }
            if ($data['settled_on'] < $entry->collection_date) {
                throw ValidationException::withMessages(['settled_on' => 'Banka geçiş tarihi POS tahsilatından önce olamaz.']);
            }
            if ($entry->last_pre_settlement_refund_on !== null && $data['settled_on'] < $entry->last_pre_settlement_refund_on) {
                throw ValidationException::withMessages(['settled_on' => 'Geçiş tarihi kayıtlı POS iade teyidinden önce. Sağlayıcı ve banka kayıtlarını finans sorumlusuna iletin.']);
            }
            if ($data['commission_cents'] < 0 || $data['commission_cents'] >= (int) $entry->remaining_cents) {
                throw ValidationException::withMessages(['commission' => 'Komisyon sıfır veya bankaya geçecek brüt tutardan düşük olmalıdır.']);
            }

            $bank = $data['bank_account_id'];
            if (! $this->treasury->accounts($company)->where(['id' => $bank, 'method' => 'bank'])->exists()) {
                throw ValidationException::withMessages(['bank_account_id' => 'Bu firmaya ait bir banka hesabı seçin.']);
            }
            $this->treasury->ensureAccountOpen($company, $bank, $data['settled_on']);

            DB::table('pos_settlements')->insert($data + [
                'customer_pos_receipt_id' => $receipt, 'net_cents' => (int) $entry->remaining_cents - $data['commission_cents'],
                'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }
}
