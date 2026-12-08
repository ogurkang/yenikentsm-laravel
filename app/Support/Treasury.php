<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Brick\Math\BigInteger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Treasury
{
    public function accounts(int $company): Builder
    {
        return DB::table('treasury_accounts')->where('company_id', $company);
    }

    public function statement(int $company, int $account): Builder
    {
        $movements = DB::table('treasury_movements')->where('company_id', $company)
            ->where(function (Builder $query) use ($account): void {
                $query->where('account_id', $account)->orWhere('destination_id', $account);
            })->selectRaw("id, kind, movement_date, note, actor_name, recorded_at,
                CASE WHEN destination_id = ? THEN account_id ELSE destination_id END AS counterparty_id,
                CASE WHEN destination_id = ? OR kind IN ('in', 'opening') THEN amount_cents ELSE -amount_cents END AS signed_cents",
                [$account, $account]);
        $payments = DB::table('supplier_payment_treasury_links as link')
            ->join('supplier_payments as payment', 'payment.id', '=', 'link.payment_id')
            ->join('suppliers as supplier', 'supplier.id', '=', 'payment.supplier_id')
            ->where('link.company_id', $company)->where('link.account_id', $account)
            ->selectRaw("payment.id, 'supplier_payment' AS kind, payment.payment_date AS movement_date,
                supplier.name AS note, payment.actor_name, payment.recorded_at, NULL AS counterparty_id,
                -CAST(payment.amount_cents AS SIGNED) AS signed_cents");
        $corrections = $this->corrections($company, $account)->where('correction.decision', 'approved')
            ->selectRaw("correction.id, 'opening_correction' AS kind, opening.movement_date, correction.reason AS note,
                correction.reviewer_name AS actor_name, correction.decided_at AS recorded_at, NULL AS counterparty_id,
                correction.target_cents - correction.previous_cents AS signed_cents");

        $cashDifferences = DB::table('treasury_cash_counts')->where(['company_id' => $company, 'account_id' => $account, 'decision' => 'approved'])
            ->selectRaw("id, 'cash_difference' AS kind, count_date AS movement_date, reason AS note,
                reviewer_name AS actor_name, decided_at AS recorded_at, NULL AS counterparty_id,
                CAST(counted_cents AS SIGNED) - expected_cents AS signed_cents");

        $expenses = DB::table('expense_payments as payment')->join('expenses as expense', 'expense.id', '=', 'payment.expense_id')
            ->where('payment.company_id', $company)->where('payment.account_id', $account)
            ->selectRaw("payment.id, 'expense_payment' AS kind, payment.payment_date AS movement_date, expense.description AS note,
                payment.actor_name, payment.recorded_at, NULL AS counterparty_id, -CAST(payment.amount_cents AS SIGNED) AS signed_cents");

        $collectionEntries = DB::table('customer_collections as entry')
            ->join('customers as customer', 'customer.id', '=', 'entry.customer_id')->where('entry.company_id', $company)
            ->selectRaw("entry.id, 'customer_collection' AS kind, entry.collection_date AS movement_date, customer.name AS note,
                entry.actor_name, entry.recorded_at, NULL AS counterparty_id");
        $collections = (clone $collectionEntries)->where('entry.account_id', $account)
            ->whereNotExists(DB::table('customer_collection_payments')->whereColumn('customer_collection_id', 'entry.id'))
            ->selectRaw('CAST(entry.amount_cents AS SIGNED) AS signed_cents');
        $splitCollections = $collectionEntries->join('customer_collection_payments as part', 'part.customer_collection_id', '=', 'entry.id')
            ->where('part.account_id', $account)->selectRaw('CAST(part.amount_cents AS SIGNED) AS signed_cents');

        $posSettlements = DB::table('pos_settlements as settlement')
            ->join('customer_pos_receipts as pos', 'pos.id', '=', 'settlement.customer_pos_receipt_id')
            ->where(['pos.company_id' => $company, 'settlement.bank_account_id' => $account])
            ->selectRaw("settlement.id, 'pos_settlement' AS kind, settlement.settled_on AS movement_date,
                pos.transaction_reference AS note, settlement.actor_name, settlement.recorded_at, NULL AS counterparty_id,
                CAST(settlement.net_cents AS SIGNED) AS signed_cents");

        $posRefunds = DB::table('pos_refunds as refund')
            ->join('customer_pos_receipts as pos', 'pos.id', '=', 'refund.customer_pos_receipt_id')
            ->join('customer_collections as entry', 'entry.id', '=', 'pos.customer_collection_id')
            ->where(['refund.company_id' => $company, 'refund.bank_account_id' => $account])->whereNotNull('refund.confirmed_on')
            ->selectRaw("refund.id, 'pos_refund' AS kind, refund.confirmed_on AS movement_date, refund.provider_reference AS note,
                refund.confirmer_name AS actor_name, refund.confirmed_at AS recorded_at, NULL AS counterparty_id,
                -CAST(entry.amount_cents AS SIGNED) AS signed_cents");

        $productPayouts = OrderProductReturnCredits::entries()
            ->where(['product_return.company_id' => $company, 'credit.payout_account_id' => $account])->where('credit.payout_cents', '>', 0)
            ->selectRaw("credit.id, 'product_return_payout' AS kind, credit.credited_on AS movement_date, credit.payout_reference AS note,
                credit.actor_name, credit.recorded_at, NULL AS counterparty_id, -CAST(credit.payout_cents AS SIGNED) AS signed_cents");

        return DB::query()->fromSub($movements->unionAll($payments)->unionAll($corrections)->unionAll($cashDifferences)->unionAll($expenses)->unionAll($collections)->unionAll($splitCollections)->unionAll($posSettlements)->unionAll($posRefunds)->unionAll($productPayouts), 'statement_entries');
    }

    /** @param array{account_id: int, destination_id: ?int, operation: string, kind: string, amount_cents: int, movement_date: string, note: string} $data */
    public function recordMovement(int $company, array $data, User $actor): void
    {
        if ($data['kind'] !== 'opening' && $data['amount_cents'] <= 0) {
            throw ValidationException::withMessages(['amount' => 'Hareket tutarı sıfırdan büyük olmalıdır.']);
        }
        $operation = strtolower($data['operation']);
        $hash = hash('sha256', json_encode([$data, $actor->getKey()], JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($company, $data, $actor, $operation, $hash): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $movements = DB::table('treasury_movements')->where('company_id', $company);
            $previous = (clone $movements)->where('operation_id', $operation)->value('request_hash');
            if ($previous !== null) {
                if ($previous !== $hash) {
                    throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş. Yeni işlem için sayfayı yenileyin.']);
                }

                return;
            }
            $account = $data['account_id'];
            $this->ensureOpen($company, $data['movement_date']);
            $destination = $data['destination_id'];
            if (! $this->accounts($company)->where('id', $account)->exists()) {
                throw ValidationException::withMessages(['account_id' => 'Bu firmaya ait bir hesap seçin.']);
            }
            if ($data['kind'] === 'transfer' && ($account === $destination || ! $this->accounts($company)->where('id', $destination)->exists())) {
                throw ValidationException::withMessages(['destination_id' => 'Bu firmaya ait farklı bir hedef hesap seçin.']);
            }
            if ($data['kind'] === 'opening') {
                if ((clone $movements)->where(['account_id' => $account, 'kind' => 'opening'])->exists()) {
                    throw ValidationException::withMessages(['account_id' => 'Bu hesap için açılış bakiyesi daha önce kaydedildi.']);
                }
                if ($this->statement($company, $account)->where('movement_date', '<', $data['movement_date'])->exists()) {
                    throw ValidationException::withMessages(['movement_date' => 'Açılış tarihi ilk hareketten sonra olamaz.']);
                }
            }
            if ($data['kind'] !== 'opening') {
                $this->checkOpeningDate($company, $account, $data['movement_date']);
                if ($destination !== null) {
                    $this->checkOpeningDate($company, $destination, $data['movement_date']);
                }
            }

            DB::table('treasury_movements')->insert([
                'company_id' => $company, 'account_id' => $account, 'destination_id' => $destination, 'operation_id' => $operation,
                'request_hash' => $hash, 'kind' => $data['kind'], 'amount_cents' => $data['amount_cents'],
                'movement_date' => $data['movement_date'], 'note' => $data['note'],
                'actor_id' => $actor->getKey(), 'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function balance(int $company, int $account): BigInteger
    {
        return BigInteger::of((string) $this->statement($company, $account)->sum('signed_cents'));
    }

    private function checkOpeningDate(int $company, int $account, string $date): void
    {
        $opening = DB::table('treasury_movements')->where(['company_id' => $company, 'account_id' => $account, 'kind' => 'opening'])->value('movement_date');
        if ($opening !== null && $date < $opening) {
            throw ValidationException::withMessages(['movement_date' => 'İşlem tarihi hesabın açılış tarihinden önce olamaz.']);
        }
    }

    public function ensureAccountOpen(int $company, int $account, string $date): void
    {
        $this->ensureOpen($company, $date);
        $this->checkOpeningDate($company, $account, $date);
    }

    public function periods(int $company): Builder
    {
        return DB::table('treasury_period_events')->where('company_id', $company);
    }

    public function ensureOpen(int $company, string $date): void
    {
        if ($this->periods($company)->where('period', substr($date, 0, 7))->orderByDesc('id')->value('action') === 'closed') {
            throw ValidationException::withMessages(['movement_date' => 'Bu kasa ve banka dönemi kapalı. İşlem için yetkili yöneticinin dönemi yeniden açması gerekir.']);
        }
    }

    public function changePeriod(int $company, string $period, string $action, string $operation, string $reason, User $actor): void
    {
        DB::transaction(function () use ($company, $period, $action, $operation, $reason, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $events = $this->periods($company);
            $previous = (clone $events)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ($previous->period !== $period || $previous->action !== $action || $previous->reason !== $reason || (int) $previous->actor_id !== (int) $actor->id) {
                    throw ValidationException::withMessages(['period' => 'Bu form farklı bilgilerle kaydedilmiş.']);
                }

                return;
            }
            $current = $events->where('period', $period)->orderByDesc('id')->value('action') ?? 'opened';
            if ($current === $action) {
                throw ValidationException::withMessages(['period' => 'Dönem zaten seçilen durumda.']);
            }
            if ($action === 'closed') {
                $cutoff = Carbon::parse($period.'-01')->endOfMonth()->toDateString();
                $unresolved = DB::table('treasury_cash_counts as cash_count')->where('company_id', $company)->where('count_date', '<=', $cutoff)
                    ->where(function (Builder $query) use ($cutoff): void {
                        $query->whereNull('decision')->orWhere(function (Builder $rejected) use ($cutoff): void {
                            $rejected->where('decision', 'rejected')->whereNotExists(function (Builder $later) use ($cutoff): void {
                                $later->selectRaw('1')->from('treasury_cash_counts as recount')
                                    ->whereColumn('recount.company_id', 'cash_count.company_id')->whereColumn('recount.account_id', 'cash_count.account_id')
                                    ->whereColumn('recount.id', '>', 'cash_count.id')->whereColumn('recount.count_date', '>=', 'cash_count.count_date')
                                    ->where('recount.count_date', '<=', $cutoff)->whereIn('recount.decision', ['approved', 'matched']);
                            });
                        });
                    })->exists();
                if ($unresolved) {
                    throw ValidationException::withMessages(['period' => 'Çözülmemiş kasa farkı var. Sayım kararını tamamlayın veya yeniden sayım yapın.']);
                }
            }
            DB::table('treasury_period_events')->insert([
                'company_id' => $company, 'period' => $period, 'action' => $action, 'operation_id' => $operation,
                'reason' => $reason, 'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function corrections(int $company, int $account): Builder
    {
        return DB::table('treasury_opening_corrections as correction')->join('treasury_movements as opening', 'opening.id', '=', 'correction.opening_id')
            ->where('opening.company_id', $company)->where('opening.account_id', $account)->where('opening.kind', 'opening');
    }

    public function requestCorrection(int $company, int $account, string $operation, int $target, string $reason, User $actor): void
    {
        DB::transaction(function () use ($company, $account, $operation, $target, $reason, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $opening = DB::table('treasury_movements')->where(['company_id' => $company, 'account_id' => $account, 'kind' => 'opening'])->first();
            if ($opening === null) {
                throw ValidationException::withMessages(['target' => 'Önce hesabın açılış bakiyesini kaydedin.']);
            }
            $corrections = DB::table('treasury_opening_corrections')->where('opening_id', $opening->id);
            $previous = (clone $corrections)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ((int) $previous->target_cents !== $target || $previous->reason !== $reason || (int) $previous->requested_by !== (int) $actor->id) {
                    throw ValidationException::withMessages(['target' => 'Bu form farklı bilgilerle kaydedilmiş.']);
                }

                return;
            }
            if ((clone $corrections)->whereNull('decision')->exists()) {
                throw ValidationException::withMessages(['target' => 'Bu hesap için onay bekleyen bir düzeltme var.']);
            }
            $current = (int) ($corrections->where('decision', 'approved')->orderByDesc('id')->value('target_cents') ?? $opening->amount_cents);
            if ($target === $current) {
                throw ValidationException::withMessages(['target' => 'Yeni tutar mevcut açılış bakiyesinden farklı olmalı.']);
            }
            DB::table('treasury_opening_corrections')->insert([
                'opening_id' => $opening->id, 'operation_id' => $operation, 'previous_cents' => $current, 'target_cents' => $target,
                'reason' => $reason, 'requested_by' => $actor->id, 'requester_name' => $actor->name, 'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function decideCorrection(int $company, int $account, int $id, string $decision, ?string $reason, User $actor, bool $owner): void
    {
        DB::transaction(function () use ($company, $account, $id, $decision, $reason, $actor, $owner): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = $this->corrections($company, $account)->where('correction.id', $id)->first(['correction.*', 'opening.movement_date']);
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
                $this->ensureOpen($company, $entry->movement_date);
            }
            DB::table('treasury_opening_corrections')->where('id', $id)->update([
                'decision' => $decision, 'decision_reason' => $reason, 'decided_by' => $actor->id,
                'reviewer_name' => $actor->name, 'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function createAccount(int $company, string $method, string $name): void
    {
        DB::transaction(function () use ($company, $method, $name): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $accounts = $this->accounts($company)->where('method', $method);
            if ($method === 'cash' && (clone $accounts)->exists()) {
                throw ValidationException::withMessages(['name' => 'Bu firma için merkez kasa zaten tanımlı.']);
            }
            if ($accounts->where('name', $name)->exists()) {
                throw ValidationException::withMessages(['name' => 'Bu hesap adı zaten kullanılıyor.']);
            }
            DB::table('treasury_accounts')->insert(['company_id' => $company, 'method' => $method, 'name' => $name]);
        }, attempts: 3);
    }

    public function attach(int $company, int $payment, int $account, User $actor): void
    {
        DB::transaction(function () use ($company, $payment, $account, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = DB::table('supplier_payments')->where(['company_id' => $company, 'id' => $payment])->first(['method', 'payment_date']);
            abort_if($entry === null, 404);
            if (! $this->accounts($company)->where(['id' => $account, 'method' => $entry->method])->exists()) {
                throw ValidationException::withMessages(['treasury_account_id' => 'Ödeme yöntemine uygun, bu firmaya ait bir kasa veya banka hesabı seçin.']);
            }
            $previous = DB::table('supplier_payment_treasury_links')->where(['company_id' => $company, 'payment_id' => $payment])->value('account_id');
            if ($previous !== null) {
                if ((int) $previous !== $account) {
                    throw ValidationException::withMessages(['treasury_account_id' => 'Bu ödeme daha önce bir hesaba bağlandı.']);
                }

                return;
            }
            $this->ensureAccountOpen($company, $account, $entry->payment_date);
            DB::table('supplier_payment_treasury_links')->insert([
                'company_id' => $company, 'payment_id' => $payment, 'account_id' => $account, 'actor_id' => $actor->getKey(),
                'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }
}
