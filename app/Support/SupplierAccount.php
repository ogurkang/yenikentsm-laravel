<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SupplierAccount
{
    public function entries(int $company, int $supplier): Builder
    {
        $purchases = $this->purchases($company, $supplier)
            ->selectRaw("'purchase' AS kind, purchase.id AS id, purchase.id AS purchase_id, purchase.warehouse_id, purchase.document_number,
                purchase.document_date AS effective_date, purchase.due_date, purchase.recorded_at, purchase.actor_name,
                NULL AS amount_cents, NULL AS payment_method, 0 AS opening_allocation_cents");
        $returns = $this->purchases($company, $supplier)
            ->join('stock_supplier_returns as entry', 'entry.purchase_id', '=', 'purchase.id')
            ->join('users as reviewer', 'reviewer.id', '=', 'entry.decided_by')
            ->where('entry.decision', 'approved')
            ->selectRaw("'return' AS kind, entry.id AS id, purchase.id AS purchase_id, purchase.warehouse_id, purchase.document_number,
                NULL AS effective_date, NULL AS due_date, entry.decided_at AS recorded_at, reviewer.name AS actor_name,
                NULL AS amount_cents, NULL AS payment_method, 0 AS opening_allocation_cents");
        $payments = $this->payments($company, $supplier)
            ->selectRaw("'payment' AS kind, id, NULL AS purchase_id, NULL AS warehouse_id, reference AS document_number,
                payment_date AS effective_date, NULL AS due_date, recorded_at, actor_name, amount_cents, method AS payment_method, opening_allocation_cents");
        $advances = $this->advances($company, $supplier)
            ->selectRaw("'advance' AS kind, id, NULL AS purchase_id, NULL AS warehouse_id, note AS document_number,
                NULL AS effective_date, NULL AS due_date, recorded_at, actor_name, amount_cents, NULL AS payment_method, opening_allocation_cents");
        $opening = $this->opening($company)->where('supplier_id', $supplier)
            ->selectRaw("'opening' AS kind, id, NULL AS purchase_id, NULL AS warehouse_id, reason AS document_number,
                opening_date AS effective_date, NULL AS due_date, recorded_at, actor_name, signed_cents AS amount_cents,
                NULL AS payment_method, 0 AS opening_allocation_cents");

        $corrections = $this->corrections($company, $supplier)->where('correction.decision', 'approved')
            ->selectRaw("'opening_correction' AS kind, correction.id, NULL AS purchase_id, NULL AS warehouse_id, correction.reason AS document_number,
                opening.opening_date AS effective_date, NULL AS due_date, correction.decided_at AS recorded_at, correction.reviewer_name AS actor_name,
                correction.target_cents - correction.previous_cents AS amount_cents, NULL AS payment_method, 0 AS opening_allocation_cents");

        return DB::query()->fromSub($purchases->unionAll($returns)->unionAll($payments)->unionAll($advances)->unionAll($opening)->unionAll($corrections), 'account_entries');
    }

    private function opening(int $company): Builder
    {
        return DB::table('supplier_opening_balances')->where('company_id', $company);
    }

    public function hasOpening(int $company, int $supplier): bool
    {
        return $this->opening($company)->where('supplier_id', $supplier)->exists();
    }

    public function recordOpening(int $company, int $supplier, string $operation, int $cents, string $date, string $reason, User $actor, Treasury $treasury): void
    {
        DB::transaction(function () use ($company, $supplier, $operation, $cents, $date, $reason, $actor, $treasury): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            abort_unless(DB::table('suppliers')->where(['company_id' => $company, 'id' => $supplier])->exists(), 404);
            $previous = $this->opening($company)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ((int) $previous->supplier_id !== $supplier || (int) $previous->signed_cents !== $cents || $previous->opening_date !== $date
                    || $previous->reason !== $reason || (int) $previous->actor_id !== (int) $actor->id) {
                    throw ValidationException::withMessages(['opening_amount' => 'Bu form farklı bilgilerle kaydedilmiş.']);
                }

                return;
            }
            $this->validateOpening($company, $supplier, $date, $treasury);
            $this->opening($company)->insert([
                'company_id' => $company, 'supplier_id' => $supplier, 'operation_id' => $operation, 'signed_cents' => $cents,
                'opening_date' => $date, 'reason' => $reason, 'actor_id' => $actor->id,
                'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function validateOpening(int $company, int $supplier, string $date, Treasury $treasury): void
    {
        if ($this->hasOpening($company, $supplier)) {
            throw ValidationException::withMessages(['opening_amount' => 'Bu tedarikçinin açılış bakiyesi zaten kayıtlı.']);
        }
        $treasury->ensureOpen($company, $date);
        if ($this->purchases($company, $supplier)->where('purchase.document_date', '<', $date)->exists()
            || $this->payments($company, $supplier)->where('payment_date', '<', $date)->exists()) {
            throw ValidationException::withMessages(['opening_date' => 'Açılış tarihi ilk alım veya ödeme tarihinden sonra olamaz.']);
        }
    }

    public function corrections(int $company, int $supplier): Builder
    {
        return DB::table('supplier_opening_corrections as correction')
            ->join('supplier_opening_balances as opening', 'opening.id', '=', 'correction.opening_id')
            ->where(['opening.company_id' => $company, 'opening.supplier_id' => $supplier]);
    }

    public function requestCorrection(int $company, int $supplier, string $operation, int $target, string $reason, User $actor): void
    {
        DB::transaction(function () use ($company, $supplier, $operation, $target, $reason, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $opening = $this->opening($company)->where('supplier_id', $supplier)->first();
            abort_if($opening === null, 404);
            $entries = DB::table('supplier_opening_corrections')->where('opening_id', $opening->id);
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
            $current = (int) ((clone $entries)->where('decision', 'approved')->orderByDesc('id')->value('target_cents') ?? $opening->signed_cents);
            if ($target === $current) {
                throw ValidationException::withMessages(['target' => 'Yeni tutar mevcut açılış bakiyesinden farklı olmalı.']);
            }
            DB::table('supplier_opening_corrections')->insert([
                'opening_id' => $opening->id, 'operation_id' => $operation, 'previous_cents' => $current, 'target_cents' => $target,
                'reason' => $reason, 'requested_by' => $actor->id, 'requester_name' => $actor->name, 'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function decideCorrection(int $company, int $supplier, int $id, string $decision, ?string $reason, User $actor, bool $owner, Treasury $treasury): void
    {
        DB::transaction(function () use ($company, $supplier, $id, $decision, $reason, $actor, $owner, $treasury): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = $this->corrections($company, $supplier)->where('correction.id', $id)->first(['correction.*', 'opening.opening_date']);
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
                $treasury->ensureOpen($company, $entry->opening_date);
            }
            DB::table('supplier_opening_corrections')->where('id', $id)->update([
                'decision' => $decision, 'decision_reason' => $reason, 'decided_by' => $actor->id,
                'reviewer_name' => $actor->name, 'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    private function currentOpening(int $company, int $supplier, ?string $date = null): int
    {
        $opening = $this->opening($company)->where('supplier_id', $supplier)
            ->when($date !== null, fn (Builder $query) => $query->where('opening_date', '<=', $date))->first(['signed_cents']);
        if ($opening === null) {
            return 0;
        }

        return (int) ($this->corrections($company, $supplier)->where('correction.decision', 'approved')
            ->orderByDesc('correction.id')->value('target_cents') ?? $opening->signed_cents);
    }

    private function openingDue(int $company, int $supplier, string|int $signedCents): BigDecimal
    {
        $paid = self::fromCents((string) $this->payments($company, $supplier)->sum('opening_allocation_cents'))
            ->plus(self::fromCents((string) $this->advances($company, $supplier)->sum('opening_allocation_cents')));

        return BigDecimal::max(self::fromCents((string) $signedCents)->minus($paid), BigDecimal::zero()->toScale(2));
    }

    /** @return Generator<int, object> */
    public function documents(int $company, int $supplier, ?int $selected = null): Generator
    {
        $approved = $this->purchases($company, $supplier)->join('stock_supplier_returns as entry', 'entry.purchase_id', '=', 'purchase.id')
            ->where('entry.decision', 'approved')
            ->selectRaw('entry.receipt_movement_id, SUM(entry.quantity) AS returned_quantity')->groupBy('entry.receipt_movement_id');
        $paymentAllocations = $this->payments($company, $supplier)
            ->join('supplier_payment_allocations as allocation', 'allocation.payment_id', '=', 'supplier_payments.id')
            ->select('allocation.purchase_id', 'allocation.amount_cents');
        $advanceAllocations = $this->advances($company, $supplier)
            ->join('supplier_advance_allocations as allocation', 'allocation.application_id', '=', 'supplier_advance_applications.id')
            ->select('allocation.purchase_id', 'allocation.amount_cents');
        $allocated = DB::query()->fromSub($paymentAllocations->unionAll($advanceAllocations), 'allocation')
            ->selectRaw('allocation.purchase_id, SUM(allocation.amount_cents) AS allocated_cents')->groupBy('allocation.purchase_id');
        $lines = $this->purchaseLines($company, $supplier)
            ->when($selected !== null, fn (Builder $query) => $query->where('purchase.id', $selected))
            ->leftJoinSub($approved, 'returned', 'returned.receipt_movement_id', '=', 'line.movement_id')
            ->leftJoinSub($allocated, 'allocated', 'allocated.purchase_id', '=', 'purchase.id')
            ->select('purchase.id', 'purchase.document_number', 'purchase.document_date', 'line.unit_price', 'line.unit_discount',
                'line.vat_rate', 'receipt.quantity', 'returned.returned_quantity', 'allocated.allocated_cents')
            ->orderBy('purchase.document_date')->orderBy('purchase.id')
            ->cursor();
        $document = null;
        foreach ($lines as $line) {
            if ($document === null || $document->id !== $line->id) {
                if ($document !== null) {
                    yield $this->withOpenAmount($document);
                }
                $document = (object) [
                    'id' => $line->id, 'number' => $line->document_number, 'date' => $line->document_date,
                    'net' => BigDecimal::zero()->toScale(2), 'allocated' => self::fromCents((string) ($line->allocated_cents ?? 0)),
                ];
            }
            $document->net = $document->net->plus($this->gross($line, (int) $line->quantity))
                ->minus($this->gross($line, (int) $line->returned_quantity));
        }
        if ($document !== null) {
            yield $this->withOpenAmount($document);
        }
    }

    /** @return array{balance: BigDecimal, open: BigDecimal, opening_due: BigDecimal, advance: BigDecimal, documents: list<object>} */
    public function summary(int $company, int $supplier): array
    {
        $opening = $this->currentOpening($company, $supplier);
        $net = self::fromCents((string) $opening);
        $openingDue = $this->openingDue($company, $supplier, $opening);
        $open = $openingDue;
        $documents = [];
        foreach ($this->documents($company, $supplier) as $document) {
            $net = $net->plus($document->net);
            $open = $open->plus($document->open);
            if ($document->open->isPositive() && count($documents) < 10) {
                $documents[] = $document;
            }
        }
        $paid = self::fromCents((string) $this->payments($company, $supplier)->sum('amount_cents'));
        $balance = $net->minus($paid);

        return ['balance' => $balance, 'open' => $open, 'opening_due' => $openingDue, 'advance' => $open->minus($balance), 'documents' => $documents];
    }

    /** @return array{lines: list<array{purchase_id: int, amount_cents: int}>, remaining: BigDecimal, opening_cents: int} */
    public function allocate(int $company, int $supplier, BigDecimal $amount, ?int $selected, ?string $paymentDate = null): array
    {
        $lines = [];
        $opening = $selected === null ? $this->currentOpening($company, $supplier, $paymentDate) : 0;
        $openingAllocation = $opening <= 0 ? BigDecimal::zero() : BigDecimal::min($amount, $this->openingDue($company, $supplier, $opening));
        $remaining = $amount->minus($openingAllocation);
        foreach ($this->documents($company, $supplier, $selected) as $document) {
            if ($remaining->isZero()) {
                break;
            }
            if (! $document->open->isPositive()) {
                continue;
            }
            $allocated = BigDecimal::min($document->open, $remaining);
            $lines[] = ['purchase_id' => (int) $document->id, 'amount_cents' => $allocated->multipliedBy(100)->toBigInteger()->toInt()];
            $remaining = $remaining->minus($allocated);
            if ($remaining->isZero()) {
                break;
            }
        }

        return ['lines' => $lines, 'remaining' => $remaining, 'opening_cents' => $openingAllocation->multipliedBy(100)->toBigInteger()->toInt()];
    }

    /** @param iterable<object> $entries */
    public function fillAmounts(int $company, int $supplier, iterable $entries): void
    {
        $purchaseIds = [];
        $returnIds = [];
        $paymentIds = [];
        $advanceIds = [];
        foreach ($entries as $entry) {
            $entry->amount = BigDecimal::zero()->toScale(2);
            if ($entry->kind === 'purchase') {
                $purchaseIds[$entry->id] = $entry;
            } elseif ($entry->kind === 'return') {
                $returnIds[$entry->id] = $entry;
            } elseif (in_array($entry->kind, ['opening', 'opening_correction'], true)) {
                $entry->amount = self::fromCents((string) $entry->amount_cents);
            } else {
                $entry->amount = self::fromCents((string) $entry->amount_cents);
                $entry->allocations = $entry->opening_allocation_cents > 0 ? [(object) [
                    'document_number' => 'Açılış borcu', 'amount' => self::fromCents((string) $entry->opening_allocation_cents),
                ]] : [];
                if ($entry->kind === 'advance') {
                    $advanceIds[$entry->id] = $entry;
                } else {
                    $paymentIds[$entry->id] = $entry;
                }
            }
        }

        if ($advanceIds !== []) {
            $allocations = $this->advances($company, $supplier)
                ->join('supplier_advance_allocations as allocation', 'allocation.application_id', '=', 'supplier_advance_applications.id')
                ->join('stock_purchases as purchase', 'purchase.id', '=', 'allocation.purchase_id')
                ->whereIn('allocation.application_id', array_keys($advanceIds))->orderBy('purchase.document_date')->orderBy('purchase.id')
                ->get(['allocation.application_id', 'allocation.amount_cents', 'purchase.document_number']);
            foreach ($allocations as $allocation) {
                $allocation->amount = self::fromCents((string) $allocation->amount_cents);
                $advanceIds[$allocation->application_id]->allocations[] = $allocation;
            }
        }

        if ($paymentIds !== []) {
            $allocations = $this->payments($company, $supplier)
                ->join('supplier_payment_allocations as allocation', 'allocation.payment_id', '=', 'supplier_payments.id')
                ->join('stock_purchases as purchase', 'purchase.id', '=', 'allocation.purchase_id')
                ->whereIn('allocation.payment_id', array_keys($paymentIds))->orderBy('purchase.document_date')->orderBy('purchase.id')
                ->get(['allocation.payment_id', 'allocation.amount_cents', 'purchase.document_number']);
            foreach ($allocations as $allocation) {
                $allocation->amount = self::fromCents((string) $allocation->amount_cents);
                $paymentIds[$allocation->payment_id]->allocations[] = $allocation;
            }
        }

        if ($purchaseIds !== []) {
            $lines = $this->purchaseLines($company, $supplier)->whereIn('purchase.id', array_keys($purchaseIds))
                ->get(['line.purchase_id', 'line.unit_price', 'line.unit_discount', 'line.vat_rate', 'receipt.quantity']);
            foreach ($lines as $line) {
                $entry = $purchaseIds[$line->purchase_id];
                $entry->amount = $entry->amount->plus($this->gross($line, (int) $line->quantity));
            }
        }
        if ($returnIds === []) {
            return;
        }

        $earlierReturns = DB::table('stock_supplier_returns as earlier')
            ->whereColumn('earlier.purchase_id', 'entry.purchase_id')
            ->whereColumn('earlier.receipt_movement_id', 'entry.receipt_movement_id')->where('earlier.decision', 'approved')
            ->where(function (Builder $query): void {
                $query->whereColumn('earlier.decided_at', '<', 'entry.decided_at')
                    ->orWhere(function (Builder $tie): void {
                        $tie->whereColumn('earlier.decided_at', 'entry.decided_at')->whereColumn('earlier.id', '<', 'entry.id');
                    });
            })->selectRaw('COALESCE(SUM(earlier.quantity), 0)');
        $returns = $this->purchaseLines($company, $supplier)
            ->join('stock_supplier_returns as entry', 'entry.receipt_movement_id', '=', 'line.movement_id')
            ->whereIn('entry.id', array_keys($returnIds))->where('entry.decision', 'approved')
            ->select('entry.id', 'entry.quantity', 'line.unit_price', 'line.unit_discount', 'line.vat_rate')
            ->selectSub($earlierReturns, 'previous_quantity')->get();
        foreach ($returns as $line) {
            $previous = (int) $line->previous_quantity;
            $returnIds[$line->id]->amount = $this->gross($line, $previous + (int) $line->quantity)
                ->minus($this->gross($line, $previous));
        }
    }

    private function gross(object $line, int $quantity): BigDecimal
    {
        $taxMultiplier = BigDecimal::one()->plus(BigDecimal::of((string) $line->vat_rate)->multipliedBy('0.01'));

        return BigDecimal::of((string) $line->unit_price)->minus((string) $line->unit_discount)
            ->multipliedBy($quantity)->multipliedBy($taxMultiplier)->toScale(2, RoundingMode::HalfUp);
    }

    private function purchases(int $company, int $supplier): Builder
    {
        return DB::table('stock_purchases as purchase')->where('purchase.company_id', $company)->where('purchase.supplier_id', $supplier);
    }

    private function payments(int $company, int $supplier): Builder
    {
        return DB::table('supplier_payments')->where('supplier_payments.company_id', $company)->where('supplier_payments.supplier_id', $supplier);
    }

    private function advances(int $company, int $supplier): Builder
    {
        return DB::table('supplier_advance_applications')
            ->where('supplier_advance_applications.company_id', $company)->where('supplier_advance_applications.supplier_id', $supplier);
    }

    private function withOpenAmount(object $document): object
    {
        $document->open = BigDecimal::max($document->net->minus($document->allocated), BigDecimal::zero()->toScale(2));

        return $document;
    }

    private static function fromCents(string $cents): BigDecimal
    {
        return BigDecimal::of($cents)->multipliedBy('0.01')->toScale(2);
    }

    private function purchaseLines(int $company, int $supplier): Builder
    {
        return $this->purchases($company, $supplier)
            ->join('stock_purchase_lines as line', 'line.purchase_id', '=', 'purchase.id')
            ->join('stock_movements as receipt', 'receipt.id', '=', 'line.movement_id');
    }
}
