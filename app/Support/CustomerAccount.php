<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Brick\Math\BigInteger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CustomerAccount
{
    public function __construct(private readonly Treasury $treasury, private readonly CollectionAllocations $allocations) {}

    public function opening(int $company, int $customer): Builder
    {
        return DB::table('customer_opening_balances')->where(['company_id' => $company, 'customer_id' => $customer]);
    }

    private function collections(int $company, int $customer): Builder
    {
        return DB::table('customer_collections as entry')->where(['entry.company_id' => $company, 'entry.customer_id' => $customer]);
    }

    private function sales(int $company, int $customer): Builder
    {
        return DB::table('order_deliveries as delivery')->join('orders', 'orders.id', '=', 'delivery.order_id')
            ->where(['orders.company_id' => $company, 'orders.customer_id' => $customer]);
    }

    private function appliedDeposits(int $company, int $customer): Builder
    {
        return DB::table('order_deposit_applications as application')->join('orders', 'orders.id', '=', 'application.order_id')
            ->where(['orders.company_id' => $company, 'orders.customer_id' => $customer]);
    }

    private function posRefunds(int $company, int $customer): Builder
    {
        return DB::table('pos_refunds as refund')->join('customer_pos_receipts as pos', 'pos.id', '=', 'refund.customer_pos_receipt_id')
            ->join('customer_collections as entry', 'entry.id', '=', 'pos.customer_collection_id')
            ->where(['entry.company_id' => $company, 'entry.customer_id' => $customer])->whereNotNull('refund.confirmed_on');
    }

    private function productReturnCredits(int $company, int $customer): Builder
    {
        return OrderProductReturnCredits::entries()->join('orders as source_order', 'source_order.id', '=', 'original_delivery.order_id')
            ->where(['source_order.company_id' => $company, 'source_order.customer_id' => $customer]);
    }

    public function entries(int $company, int $customer): Builder
    {
        $opening = $this->opening($company, $customer)->selectRaw("'opening' AS kind, id, opening_date AS effective_date,
            signed_cents, reason AS reference, NULL AS fund_name, actor_name, recorded_at");
        $collections = $this->collections($company, $customer)->leftJoin('treasury_accounts as fund', 'fund.id', '=', 'entry.account_id')
            ->selectRaw("'collection' AS kind, entry.id, entry.collection_date AS effective_date, -CAST(entry.amount_cents AS SIGNED) AS signed_cents,
                entry.reference, COALESCE(fund.name, 'POS') AS fund_name, entry.actor_name, entry.recorded_at");

        $corrections = $this->corrections($company, $customer)->where('correction.decision', 'approved')
            ->selectRaw("'opening_correction' AS kind, correction.id, opening.opening_date AS effective_date,
                correction.target_cents - correction.previous_cents AS signed_cents, correction.reason AS reference,
                NULL AS fund_name, correction.reviewer_name AS actor_name, correction.decided_at AS recorded_at");

        $sales = $this->sales($company, $customer)->selectRaw("'sale' AS kind, delivery.id, delivery.delivered_on AS effective_date,
            delivery.gross_cents AS signed_cents, CAST(delivery.order_id AS CHAR) AS reference, NULL AS fund_name, delivery.actor_name, delivery.recorded_at");
        $deposits = $this->appliedDeposits($company, $customer)->selectRaw("'order_deposit' AS kind, application.id, application.applied_on AS effective_date,
            -CAST(application.amount_cents AS SIGNED) AS signed_cents, CAST(application.order_id AS CHAR) AS reference,
            NULL AS fund_name, application.actor_name, application.recorded_at");

        $advances = DB::table('customer_advance_applications')->where(['company_id' => $company, 'customer_id' => $customer])
            ->selectRaw("'advance_application' AS kind, id, applied_on AS effective_date, 0 AS signed_cents,
                NULL AS reference, NULL AS fund_name, actor_name, recorded_at");

        $refunds = $this->posRefunds($company, $customer)->selectRaw("'pos_refund' AS kind, refund.id, refund.confirmed_on AS effective_date,
            entry.amount_cents AS signed_cents, refund.provider_reference AS reference, 'POS' AS fund_name, refund.confirmer_name AS actor_name,
            refund.confirmed_at AS recorded_at");

        $credits = $this->productReturnCredits($company, $customer)->selectRaw("'product_return_credit' AS kind, credit.id, credit.credited_on AS effective_date,
            -CAST(credit.amount_cents AS SIGNED) AS signed_cents, credit.reason AS reference,
            CASE WHEN credit.offset_cents > 0 THEN 'Sipariş mahsubu' END AS fund_name, credit.actor_name, credit.recorded_at");
        $payouts = $this->productReturnCredits($company, $customer)
            ->leftJoin('treasury_accounts as fund', 'fund.id', '=', 'credit.payout_account_id')->where('credit.payout_cents', '>', 0)
            ->selectRaw("'product_return_payout' AS kind, credit.id, credit.credited_on AS effective_date,
                CAST(credit.payout_cents AS SIGNED) AS signed_cents, credit.payout_reference AS reference, COALESCE(fund.name, 'POS') AS fund_name, credit.actor_name, credit.recorded_at");

        return DB::query()->fromSub($opening->unionAll($collections)->unionAll($corrections)->unionAll($sales)->unionAll($deposits)->unionAll($advances)->unionAll($refunds)->unionAll($credits)->unionAll($payouts), 'customer_account_entries');
    }

    /** @return array{balance: BigInteger, debt: BigInteger, advance: BigInteger} */
    public function summary(int $company, int $customer): array
    {
        $opening = $this->corrections($company, $customer)->where('correction.decision', 'approved')->orderByDesc('correction.id')->value('correction.target_cents')
            ?? $this->opening($company, $customer)->value('signed_cents') ?? 0;
        $total = $this->collections($company, $customer)->sum('amount_cents');
        $sales = $this->sales($company, $customer)->sum('delivery.gross_cents');
        $deposits = $this->appliedDeposits($company, $customer)->sum('application.amount_cents');
        $refunds = $this->posRefunds($company, $customer)->sum('entry.amount_cents');
        $credits = $this->productReturnCredits($company, $customer)->sum(DB::raw('credit.amount_cents - credit.payout_cents'));
        $balance = BigInteger::of((string) $opening)->plus((string) $sales)->minus((string) $total)->minus((string) $deposits)->plus((string) $refunds)->minus((string) $credits);

        return ['balance' => $balance, 'debt' => BigInteger::max(0, $balance), 'advance' => BigInteger::max(0, $balance->negated())];
    }

    /** @param array{operation_id: string, signed_cents: int, opening_date: string, reason: string} $data */
    public function recordOpening(int $company, int $customer, array $data, User $actor): void
    {
        $this->write('customer_opening_balances', $company, $customer, $data, $actor, function () use ($company, $customer, $data): void {
            if ($data['signed_cents'] === 0) {
                throw ValidationException::withMessages(['opening_amount' => 'Açılış tutarı sıfırdan büyük olmalıdır.']);
            }
            $this->validateOpening($company, $customer, $data['opening_date']);
        });
    }

    public function validateOpening(int $company, int $customer, string $date): void
    {
        if ($this->opening($company, $customer)->exists()) {
            throw ValidationException::withMessages(['opening_amount' => 'Bu müşterinin açılış bakiyesi zaten kayıtlı.']);
        }
        $this->treasury->ensureOpen($company, $date);
        if ($this->sales($company, $customer)->where('delivery.delivered_on', '<', $date)->exists()) {
            throw ValidationException::withMessages(['opening_date' => 'Açılış tarihi ilk satıştan sonra olamaz.']);
        }
        if ($this->collections($company, $customer)->where('collection_date', '<', $date)->exists()) {
            throw ValidationException::withMessages(['opening_date' => 'Açılış tarihi ilk tahsilattan sonra olamaz.']);
        }
    }

    public function corrections(int $company, int $customer): Builder
    {
        return DB::table('customer_opening_corrections as correction')
            ->join('customer_opening_balances as opening', 'opening.id', '=', 'correction.opening_id')
            ->where(['opening.company_id' => $company, 'opening.customer_id' => $customer]);
    }

    public function requestCorrection(int $company, int $customer, string $operation, int $target, string $reason, User $actor): void
    {
        DB::transaction(function () use ($company, $customer, $operation, $target, $reason, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $opening = $this->opening($company, $customer)->first();
            abort_if($opening === null, 404);
            $entries = DB::table('customer_opening_corrections')->where('opening_id', $opening->id);
            $previous = (clone $entries)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ((int) $previous->target_cents !== $target || $previous->reason !== $reason || (int) $previous->requested_by !== (int) $actor->id) {
                    throw ValidationException::withMessages(['target' => 'Bu form farklı bilgilerle kaydedilmiş.']);
                }

                return;
            }
            if ((clone $entries)->whereNull('decision')->exists()) {
                throw ValidationException::withMessages(['target' => 'Bu hesap için onay bekleyen düzeltme var.']);
            }
            $current = (int) ($entries->where('decision', 'approved')->orderByDesc('id')->value('target_cents') ?? $opening->signed_cents);
            if ($target === $current) {
                throw ValidationException::withMessages(['target' => 'Yeni tutar mevcut açılış bakiyesinden farklı olmalı.']);
            }
            DB::table('customer_opening_corrections')->insert([
                'opening_id' => $opening->id, 'operation_id' => $operation, 'previous_cents' => $current, 'target_cents' => $target,
                'reason' => $reason, 'requested_by' => $actor->id, 'requester_name' => $actor->name, 'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function decideCorrection(int $company, int $customer, int $id, string $decision, ?string $reason, User $actor, bool $owner): void
    {
        DB::transaction(function () use ($company, $customer, $id, $decision, $reason, $actor, $owner): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = $this->corrections($company, $customer)->where('correction.id', $id)->first(['correction.*', 'opening.opening_date']);
            abort_if($entry === null, 404);
            if ($decision === 'approved' && (int) $entry->requested_by === (int) $actor->id && ! $owner) {
                throw new PermissionDenied(false, 'Kendi açılış düzeltme talebinizi onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
            }
            if ($entry->decision !== null) {
                if ($entry->decision === $decision && (int) $entry->decided_by === (int) $actor->id && $entry->decision_reason === $reason) {
                    return;
                }
                throw ValidationException::withMessages(['decision' => 'Bu düzeltme için daha önce karar verildi.']);
            }
            if ($decision === 'approved') {
                $this->treasury->ensureOpen($company, $entry->opening_date);
            }
            DB::table('customer_opening_corrections')->where('id', $id)->update([
                'decision' => $decision, 'decision_reason' => $reason, 'decided_by' => $actor->id,
                'reviewer_name' => $actor->name, 'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function paymentHistory(int $company, int $customer, array $collectionIds): Collection
    {
        return DB::table('customer_collection_payments as payment')
            ->join('customer_collections as entry', 'entry.id', '=', 'payment.customer_collection_id')
            ->join('treasury_accounts as fund', 'fund.id', '=', 'payment.account_id')
            ->where(['entry.company_id' => $company, 'entry.customer_id' => $customer])
            ->whereIn('entry.id', $collectionIds)->orderBy('payment.id')
            ->get(['payment.customer_collection_id', 'payment.amount_cents', 'fund.name', 'fund.method'])->groupBy('customer_collection_id');
    }

    /**
     * @param  array{operation_id: string, amount_cents: int, collection_date: string, account_id: int, reference: ?string}  $data
     * @param  list<array{account_id: int, amount_cents: int}>  $additional
     */
    public function collect(int $company, int $customer, array $data, User $actor, ?int $order = null, array $additional = []): void
    {
        usort($additional, static fn (array $left, array $right): int => $left['account_id'] <=> $right['account_id']);
        $parts = [['account_id' => $data['account_id'], 'amount_cents' => $data['amount_cents']], ...$additional];
        $context = $order === null ? [] : ['order_id' => $order];
        if ($additional !== []) {
            $context['payment_parts'] = $parts;
            $data['amount_cents'] = array_sum(array_column($parts, 'amount_cents'));
        }

        $this->write('customer_collections', $company, $customer, $data, $actor, function () use ($company, $customer, $data, $parts): void {
            $accounts = array_column($parts, 'account_id');
            if (count($accounts) !== count(array_unique($accounts))) {
                throw ValidationException::withMessages(['payments' => 'Her hesap için tek ödeme satırı girin.']);
            }
            foreach ($parts as $part) {
                if ($part['amount_cents'] <= 0) {
                    throw ValidationException::withMessages(['amount' => 'Her ödeme tutarı sıfırdan büyük olmalıdır.']);
                }
                if (! $this->treasury->accounts($company)->where('id', $part['account_id'])->exists()) {
                    throw ValidationException::withMessages(['account_id' => 'Bu firmaya ait kasa veya banka hesaplarını seçin.']);
                }
            }
            $this->ensureCollectionDate($company, $customer, $data['collection_date']);
            foreach ($parts as $part) {
                $this->treasury->ensureAccountOpen($company, $part['account_id'], $data['collection_date']);
            }
        }, $context, function (int $collection) use ($company, $customer, $data, $order, $parts): void {
            if (count($parts) > 1) {
                DB::table('customer_collection_payments')->insert(array_map(
                    static fn (array $part): array => $part + ['customer_collection_id' => $collection], $parts));
            }
            $this->allocations->allocate($company, $customer, $collection, $data['amount_cents'], $data['collection_date'], $order);
        });
    }

    /** @param array{operation_id: string, amount_cents: int, collection_date: string, reference: string} $data */
    public function collectPos(int $company, int $customer, array $data, User $actor, string $terminal, ?int $order): void
    {
        $terminal = strtoupper($terminal);
        $reference = strtoupper($data['reference']);
        $data['reference'] = $reference;
        $keys = ['company_id' => $company, 'terminal' => $terminal, 'transaction_reference' => $reference];

        $this->write('customer_collections', $company, $customer, $data + ['account_id' => null], $actor,
            function () use ($keys, $company, $customer, $data): void {
                if ($data['amount_cents'] <= 0) {
                    throw ValidationException::withMessages(['pos_amount' => 'POS tutarı sıfırdan büyük olmalıdır.']);
                }
                if (DB::table('customer_pos_receipts')->where($keys)->exists()) {
                    throw ValidationException::withMessages(['pos_reference' => 'Bu terminal ve işlem numarası daha önce kaydedildi.']);
                }

                $this->ensureCollectionDate($company, $customer, $data['collection_date']);
                $this->treasury->ensureOpen($company, $data['collection_date']);
            }, ['pos_terminal' => $terminal, 'order_id' => $order],
            function (int $collection) use ($keys, $company, $customer, $data, $order): void {
                DB::table('customer_pos_receipts')->insert($keys + ['customer_collection_id' => $collection]);
                $this->allocations->allocate($company, $customer, $collection, $data['amount_cents'], $data['collection_date'], $order);
            });
    }

    private function ensureCollectionDate(int $company, int $customer, string $date): void
    {
        $openingDate = $this->opening($company, $customer)->value('opening_date');
        if ($openingDate !== null && $date < $openingDate) {
            throw ValidationException::withMessages(['collection_date' => 'Tahsilat tarihi cari açılış tarihinden önce olamaz.']);
        }
    }

    /** @param array{operation_id: string, amount_cents: int, applied_on: string, order_id: ?int} $data */
    public function applyAdvance(int $company, int $customer, array $data, User $actor): void
    {
        $this->write('customer_advance_applications', $company, $customer, $data, $actor, function () use ($company, $customer, $data): void {
            if ($data['amount_cents'] <= 0) {
                throw ValidationException::withMessages(['advance_amount' => 'Mahsup tutarı sıfırdan büyük olmalıdır.']);
            }
            if ($data['order_id'] !== null && ! DB::table('orders')
                ->where(['company_id' => $company, 'customer_id' => $customer, 'id' => $data['order_id']])->exists()) {
                throw ValidationException::withMessages(['advance_order_id' => 'Bu müşteriye ait bir sipariş seçin.']);
            }
            $this->treasury->ensureOpen($company, $data['applied_on']);
        }, afterWrite: function (int $application) use ($company, $customer, $data): void {
            $this->allocations->applyAdvance($company, $customer, $application, $data['amount_cents'], $data['applied_on'], $data['order_id']);
        });
    }

    private function write(string $table, int $company, int $customer, array $data, User $actor, \Closure $validate, array $context = [], ?\Closure $afterWrite = null): void
    {
        $hash = hash('sha256', json_encode([$customer, $data + $context, $actor->id], JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($table, $company, $customer, $data, $actor, $hash, $validate, $afterWrite): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            abort_unless(DB::table('customers')->where(['company_id' => $company, 'id' => $customer])->exists(), 404);
            $previous = DB::table($table)->where(['company_id' => $company, 'operation_id' => $data['operation_id']])->value('request_hash');
            if ($previous !== null) {
                if ($previous !== $hash) {
                    throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş.']);
                }

                return;
            }
            $validate();
            $id = DB::table($table)->insertGetId($data + [
                'company_id' => $company, 'customer_id' => $customer, 'request_hash' => $hash,
                'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            $afterWrite?->__invoke((int) $id);
        }, attempts: 3);
    }
}
