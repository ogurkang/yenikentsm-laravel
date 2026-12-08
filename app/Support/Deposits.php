<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Brick\Math\BigInteger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Deposits
{
    public function __construct(private readonly Treasury $treasury, private readonly Orders $orders) {}

    public function packages(int $company): Builder
    {
        return DB::table('deposit_packages')->where('company_id', $company);
    }

    public function issues(int $company, int $customer): Builder
    {
        return DB::table('deposit_issues')->where(['deposit_issues.company_id' => $company, 'deposit_issues.customer_id' => $customer]);
    }

    public function returns(int $company, int $customer): Builder
    {
        return DB::table('deposit_returns')->where(['deposit_returns.company_id' => $company, 'deposit_returns.customer_id' => $customer]);
    }

    public function createPackage(int $company, string $name): void
    {
        DB::transaction(function () use ($company, $name): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            if ($this->packages($company)->where('name', $name)->exists()) {
                throw ValidationException::withMessages(['package_name' => 'Bu ambalaj türü zaten kayıtlı.']);
            }

            DB::table('deposit_packages')->insert(['company_id' => $company, 'name' => $name]);
        }, attempts: 3);
    }

    public function issueHistory(int $company, int $customer): Builder
    {
        return $this->issues($company, $customer)
            ->join('deposit_packages as package', 'package.id', '=', 'deposit_issues.deposit_package_id')
            ->join('users as actor', 'actor.id', '=', 'deposit_issues.actor_id')
            ->leftJoin('treasury_accounts as fund', 'fund.id', '=', 'deposit_issues.account_id')
            ->select('deposit_issues.*', 'deposit_issues.id as entry_id', 'package.name as package_name', 'actor.name as actor_name', 'fund.name as fund_name')
            ->selectSub($this->allocatedQuantity(), 'allocated');
    }

    public function returnHistory(int $company, int $customer): Builder
    {
        return $this->returns($company, $customer)
            ->join('deposit_packages as package', 'package.id', '=', 'deposit_returns.deposit_package_id')
            ->join('warehouses as warehouse', 'warehouse.id', '=', 'deposit_returns.warehouse_id')
            ->join('users as receiver', 'receiver.id', '=', 'deposit_returns.received_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'deposit_returns.decided_by')
            ->leftJoin('treasury_accounts as fund', 'fund.id', '=', 'deposit_returns.account_id')
            ->leftJoin('treasury_movements as movement', function ($join): void {
                $join->on('movement.company_id', '=', 'deposit_returns.company_id')
                    ->on('movement.operation_id', '=', 'deposit_returns.treasury_operation_id');
            })
            ->select('deposit_returns.*', 'deposit_returns.id as entry_id', 'package.name as package_name', 'warehouse.name as warehouse_name',
                'receiver.name as receiver_name', 'reviewer.name as reviewer_name', 'fund.name as fund_name', 'movement.amount_cents as refund_cents');
    }

    public function quote(int $company, int $customer, object $return): ?BigInteger
    {
        return $this->allocate($company, $customer, $return)['cents'] ?? null;
    }

    /** @return array{quantity: int, cents: BigInteger} */
    public function outstanding(int $company, int $customer, int $package): array
    {
        $quantity = 0;
        $cents = BigInteger::zero();
        foreach ($this->openIssues($company, $customer, $package)->cursor() as $issue) {
            $remaining = (int) $issue->quantity - (int) $issue->allocated;
            $quantity += $remaining;
            $cents = $cents->plus(BigInteger::of((string) $issue->unit_cents)->multipliedBy($remaining));
        }

        return ['quantity' => $quantity, 'cents' => $cents];
    }

    public function issue(int $company, int $customer, int $package, string $operation, int $quantity, int $unitCents,
        string $date, ?int $account, User $actor): int
    {
        if ($quantity < 1 || $quantity > 1000000 || $unitCents < 0 || $unitCents > 999999999999 || ($unitCents > 0) !== ($account !== null)) {
            throw ValidationException::withMessages(['quantity' => 'Adedi ve depozito varsa tahsilat hesabını girin.']);
        }

        return DB::transaction(function () use ($company, $customer, $package, $operation, $quantity, $unitCents, $date, $account, $actor): int {
            $this->lockCompany($company, $customer, $package);
            $values = [
                'company_id' => $company, 'customer_id' => $customer, 'deposit_package_id' => $package,
                'operation_id' => strtolower($operation), 'quantity' => $quantity, 'unit_cents' => $unitCents,
                'issued_on' => $date, 'account_id' => $account, 'actor_id' => $actor->id,
            ];
            $existing = $this->replay('deposit_issues', $values);
            if ($existing !== null) {
                return $existing;
            }

            $movement = null;
            if ($account !== null) {
                $cents = BigInteger::of($quantity)->multipliedBy($unitCents)->toInt();
                $movement = (string) Str::uuid();
                $this->moveFunds($company, $account, $movement, 'in', $date, $cents, 'Ambalaj depozitosu', $actor);
            }

            return DB::table('deposit_issues')->insertGetId($values + ['recorded_at' => $this->timestamp(), 'treasury_operation_id' => $movement]);
        }, attempts: 3);
    }

    public function receive(int $company, int $customer, int $package, string $operation, int $warehouse,
        int $quantity, string $date, bool $damaged, ?string $reason, User $actor, ?int $order = null): int
    {
        if ($quantity < 1 || $quantity > 1000000 || ($damaged && blank($reason))) {
            throw ValidationException::withMessages(['reason' => 'Adedi girin ve hasarlı ambalaj için gerekçe yazın.']);
        }

        return DB::transaction(function () use ($company, $customer, $package, $operation, $warehouse, $quantity, $date, $damaged, $reason, $actor, $order): int {
            $this->lockCompany($company, $customer, $package);
            abort_unless(DB::table('warehouses')->where(['company_id' => $company, 'id' => $warehouse])->exists(), 404);
            $values = [
                'company_id' => $company, 'customer_id' => $customer, 'deposit_package_id' => $package,
                'operation_id' => strtolower($operation), 'quantity' => $quantity, 'received_on' => $date,
                'order_id' => $order, 'warehouse_id' => $warehouse, 'damaged' => (int) $damaged, 'reason' => $reason, 'received_by' => $actor->id,
            ];
            $existing = $this->replay('deposit_returns', $values);
            if ($existing !== null) {
                return $existing;
            }

            if ($order !== null) {
                $this->orders->ensureAccepted($company, $customer, $order);
            }

            return DB::table('deposit_returns')->insertGetId($values + ['recorded_at' => $this->timestamp()]);
        }, attempts: 3);
    }

    public function decide(int $company, int $customer, int $returnId, string $decision, ?string $reason,
        ?int $account, User $actor, bool $owner, ?string $expectedCents = null, bool $offset = false): void
    {
        if (! in_array($decision, ['approved', 'rejected'], true) || ($decision === 'rejected' && (blank($reason) || $account !== null || $offset))) {
            throw ValidationException::withMessages(['decision' => 'Geçerli bir karar seçin. Ret için gerekçe yazın.']);
        }

        DB::transaction(function () use ($company, $customer, $returnId, $decision, $reason, $account, $actor, $owner, $expectedCents, $offset): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $returns = $this->returns($company, $customer);
            $return = (clone $returns)->where('id', $returnId)->first();
            abort_if($return === null, 404);
            if ((int) $return->received_by === (int) $actor->id && ! $owner) {
                throw new PermissionDenied(false, 'Kendi teslim aldığınız ambalajın iade kararını veremezsiniz. İşlemi bir yöneticiye iletin.');
            }
            if ($return->decision !== null) {
                if ($return->decision === $decision && $return->decision_reason === $reason
                    && ($return->account_id === null ? null : (int) $return->account_id) === $account
                    && ((int) $return->order_offset_cents > 0) === $offset
                    && (int) $return->decided_by === (int) $actor->id) {
                    return;
                }

                throw ValidationException::withMessages(['decision' => 'Bu iade için karar zaten kaydedildi.']);
            }

            $now = now('Europe/Istanbul');
            $date = $now->toDateString();
            $decidedAt = $now->utc()->format('Y-m-d H:i:s.u');
            $result = $decision === 'approved'
                ? $this->approve($company, $customer, $return, $account, $actor, $expectedCents, $offset, $date)
                : ['movement' => null, 'offset' => 0];
            (clone $returns)->where('id', $returnId)->update([
                'decision' => $decision, 'decision_reason' => $reason, 'account_id' => $account,
                'treasury_operation_id' => $result['movement'], 'order_offset_cents' => $result['offset'], 'decided_by' => $actor->id, 'decided_at' => $decidedAt,
            ]);
            if ($result['offset'] > 0) {
                $this->orders->applyDeposit($company, $customer, (int) $return->order_id, $date,
                    $decidedAt, $actor, return: $returnId);
            }
        }, attempts: 3);
    }

    /** @return array{movement: ?string, offset: int} */
    private function approve(int $company, int $customer, object $return, ?int $account, User $actor, ?string $expectedCents, bool $offset, string $date): array
    {
        $allocation = $this->allocate($company, $customer, $return);
        if ($allocation === null) {
            throw ValidationException::withMessages(['quantity' => 'Müşterinin bu ambalaj için açık adedi yetersiz. Gönderim kayıtlarını kontrol edin.']);
        }

        $cents = $allocation['cents'];
        if ($expectedCents !== null && ! $cents->isEqualTo($expectedCents)) {
            throw ValidationException::withMessages(['decision' => 'İade tutarı değişti. Güncel tutarı kontrol edip yeniden onaylayın.']);
        }

        $movement = null;
        $offsetCents = 0;
        if ($offset) {
            if ($return->order_id === null || $account !== null || ! $cents->isPositive()) {
                throw ValidationException::withMessages(['order_id' => 'Mahsup için depozitolu iadenin bir siparişe bağlı olması gerekir.']);
            }
            $this->treasury->ensureOpen($company, $date);
            $order = $this->orders->ensureAccepted($company, $customer, (int) $return->order_id);
            if ($cents->isGreaterThan((int) $order->total_cents - (int) $order->offset_cents - (int) $order->collected_cents
                - (int) $order->returned_cents - (int) $order->reserved_return_cents - (int) $order->product_offset_cents)) {
                throw ValidationException::withMessages(['order_id' => 'İade tutarı siparişin kalan tutarını aşıyor. Tam iade için kasa veya banka hesabı seçin.']);
            }
            $offsetCents = $cents->toInt();
        } else {
            if ($cents->isPositive() !== ($account !== null)) {
                throw ValidationException::withMessages(['account_id' => 'Depozitolu iade için ödeme hesabı seçin. Ücretsiz emanet için ödeme hesabını boş bırakın.']);
            }
            if ($account !== null) {
                $movement = (string) Str::uuid();
                $this->moveFunds($company, $account, $movement, 'out', $date, $cents->toInt(), 'Ambalaj depozito iadesi', $actor);
            }
        }

        DB::table('deposit_return_allocations')->insert($allocation['lines']);

        return ['movement' => $movement, 'offset' => $offsetCents];
    }

    /** @return array{cents: BigInteger, lines: list<array<string, int>>}|null */
    private function allocate(int $company, int $customer, object $return): ?array
    {
        $issues = $this->openIssues($company, $customer, (int) $return->deposit_package_id)
            ->where('issued_on', '<=', $return->received_on)->cursor();
        $remaining = (int) $return->quantity;
        $cents = BigInteger::zero();
        $lines = [];

        foreach ($issues as $issue) {
            $quantity = min($remaining, (int) $issue->quantity - (int) $issue->allocated);
            if ($quantity <= 0) {
                continue;
            }
            $lines[] = ['deposit_return_id' => $return->id, 'deposit_issue_id' => $issue->id, 'quantity' => $quantity];
            $cents = $cents->plus(BigInteger::of((string) $issue->unit_cents)->multipliedBy($quantity));
            $remaining -= $quantity;
            if ($remaining === 0) {
                break;
            }
        }

        return $remaining === 0 ? ['cents' => $cents, 'lines' => $lines] : null;
    }

    private function allocatedQuantity(): Builder
    {
        return DB::table('deposit_return_allocations')
            ->whereColumn('deposit_issue_id', 'deposit_issues.id')->selectRaw('COALESCE(SUM(quantity), 0)');
    }

    private function openIssues(int $company, int $customer, int $package): Builder
    {
        return $this->issues($company, $customer)->where('deposit_package_id', $package)
            ->select(['id', 'unit_cents', 'quantity'])->selectSub($this->allocatedQuantity(), 'allocated')->orderBy('issued_on')->orderBy('id');
    }

    private function lockCompany(int $company, int $customer, int $package): void
    {
        abort_if(DB::table('companies')->where('id', $company)->lockForUpdate()->value('id') === null, 404);
        abort_unless(DB::table('customers')->where(['company_id' => $company, 'id' => $customer])->exists(), 404);
        abort_unless($this->packages($company)->where('id', $package)->exists(), 404);
    }

    private function moveFunds(int $company, int $account, string $operation, string $kind, string $date, int $cents, string $note, User $actor): void
    {
        $this->treasury->recordMovement($company, [
            'account_id' => $account, 'destination_id' => null, 'operation' => $operation, 'kind' => $kind,
            'amount_cents' => $cents, 'movement_date' => $date, 'note' => $note,
        ], $actor);
    }

    private function replay(string $table, array $values): ?int
    {
        $query = DB::table($table)->where(['company_id' => $values['company_id'], 'operation_id' => $values['operation_id']]);
        $id = (clone $query)->value('id');
        if ($id !== null && ! $query->where($values)->exists()) {
            throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş. Yeni işlem için sayfayı yenileyin.']);
        }

        return $id === null ? null : (int) $id;
    }

    private function timestamp(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }
}
