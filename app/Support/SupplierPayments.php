<?php

namespace App\Support;

use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SupplierPayments
{
    public function __construct(private readonly SupplierAccount $account, private readonly Treasury $treasury) {}

    /**
     * @param  array{operation: string, amount: string, payment_date: string, method: string, reference: ?string, purchase_id: ?int, treasury_account_id?: int}  $data
     */
    public function record(int $company, int $supplier, array $data, User $actor): void
    {
        $amount = BigDecimal::of($data['amount'])->toScale(2);
        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => 'Ödeme tutarı sıfırdan büyük olmalıdır.']);
        }
        $operation = strtolower($data['operation']);
        $hash = hash('sha256', json_encode([$supplier, $data, $actor->getKey()], JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($company, $supplier, $data, $actor, $amount, $operation, $hash): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            abort_unless(DB::table('suppliers')->where(['company_id' => $company, 'id' => $supplier])->exists(), 404);
            $previous = DB::table('supplier_payments')->where(['company_id' => $company, 'operation_id' => $operation])->first();
            if ($previous !== null) {
                if ($previous->request_hash !== $hash) {
                    throw ValidationException::withMessages(['amount' => 'Bu ödeme formu farklı bilgilerle kaydedilmiş. Yeni ödeme için sayfayı yenileyin.']);
                }

                return;
            }

            $this->treasury->ensureOpen($company, $data['payment_date']);
            $allocation = $this->account->allocate($company, $supplier, $amount, $data['purchase_id'], $data['payment_date']);
            if ($data['purchase_id'] !== null && $allocation['lines'] === []) {
                throw ValidationException::withMessages(['purchase_id' => 'Bu tedarikçiye ait açık bir alım belgesi seçin.']);
            }

            $id = DB::table('supplier_payments')->insertGetId([
                'company_id' => $company, 'supplier_id' => $supplier, 'operation_id' => $operation, 'request_hash' => $hash,
                'amount_cents' => $amount->multipliedBy(100)->toBigInteger()->toInt(), 'payment_date' => $data['payment_date'],
                'opening_allocation_cents' => $allocation['opening_cents'],
                'method' => $data['method'], 'reference' => $data['reference'], 'actor_id' => $actor->getKey(),
                'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            foreach ($allocation['lines'] as $line) {
                DB::table('supplier_payment_allocations')->insert($line + ['payment_id' => $id]);
            }
            if (isset($data['treasury_account_id'])) {
                $this->treasury->attach($company, $id, $data['treasury_account_id'], $actor);
            }
        }, attempts: 3);
    }

    /** @param array{operation: string, amount: string, purchase_id: ?int, note: ?string} $data */
    public function applyAdvance(int $company, int $supplier, array $data, User $actor): void
    {
        $amount = BigDecimal::of($data['amount'])->toScale(2);
        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => 'Mahsup tutarı sıfırdan büyük olmalıdır.']);
        }
        $operation = strtolower($data['operation']);
        $hash = hash('sha256', json_encode([$supplier, $data, $actor->getKey()], JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($company, $supplier, $data, $actor, $amount, $operation, $hash): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            abort_unless(DB::table('suppliers')->where(['company_id' => $company, 'id' => $supplier])->exists(), 404);
            $previous = DB::table('supplier_advance_applications')->where(['company_id' => $company, 'operation_id' => $operation])->first();
            if ($previous !== null) {
                if ($previous->request_hash !== $hash) {
                    throw ValidationException::withMessages(['amount' => 'Bu mahsup formu farklı bilgilerle kaydedilmiş. Yeni mahsup için sayfayı yenileyin.']);
                }

                return;
            }

            $summary = $this->account->summary($company, $supplier);
            if ($amount->isGreaterThan($summary['advance'])) {
                throw ValidationException::withMessages(['amount' => 'Mahsup tutarı kullanılabilir avansı aşıyor.']);
            }
            $allocation = $this->account->allocate($company, $supplier, $amount, $data['purchase_id']);
            if (! $allocation['remaining']->isZero()) {
                $field = $data['purchase_id'] === null ? 'amount' : 'purchase_id';
                throw ValidationException::withMessages([$field => 'Mahsup tutarını karşılayacak açık alım belgesi bulunamadı.']);
            }

            $id = DB::table('supplier_advance_applications')->insertGetId([
                'company_id' => $company, 'supplier_id' => $supplier, 'operation_id' => $operation, 'request_hash' => $hash,
                'amount_cents' => $amount->multipliedBy(100)->toBigInteger()->toInt(), 'note' => $data['note'],
                'opening_allocation_cents' => $allocation['opening_cents'],
                'actor_id' => $actor->getKey(), 'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            foreach ($allocation['lines'] as $line) {
                DB::table('supplier_advance_allocations')->insert($line + ['application_id' => $id]);
            }
        }, attempts: 3);
    }
}
