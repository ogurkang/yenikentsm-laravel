<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Expenses
{
    public function __construct(private readonly Treasury $treasury) {}

    public function categories(int $company): Builder
    {
        return DB::table('expense_categories')->where('company_id', $company);
    }

    public function entries(int $company): Builder
    {
        return DB::table('expenses as expense')->join('expense_categories as category', 'category.id', '=', 'expense.category_id')
            ->where('expense.company_id', $company)->select('expense.*', 'category.name as category_name')
            ->selectSub(DB::table('expense_payments as payment')->whereColumn('payment.expense_id', 'expense.id')
                ->selectRaw('COALESCE(SUM(payment.amount_cents), 0)'), 'paid_cents');
    }

    public function createCategory(int $company, string $name): void
    {
        DB::transaction(function () use ($company, $name): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            if ($this->categories($company)->where('name', $name)->exists()) {
                throw ValidationException::withMessages(['name' => 'Bu gider türü zaten kayıtlı.']);
            }
            DB::table('expense_categories')->insert(['company_id' => $company, 'name' => $name]);
        }, attempts: 3);
    }

    /** @param array{category_id: int, operation: string, expense_date: string, description: string, amount_cents: int} $data */
    public function record(int $company, array $data, User $actor, ?array $document = null): int
    {
        return DB::transaction(function () use ($company, $data, $actor, $document): int {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $hash = $this->fingerprint($data, $actor, $document);
            $previous = $this->retry('expenses', $company, $data['operation'], $hash);
            if ($previous !== null) {
                return $previous;
            }
            $this->treasury->ensureOpen($company, $data['expense_date']);
            if (! $this->categories($company)->where('id', $data['category_id'])->exists()) {
                throw ValidationException::withMessages(['category_id' => 'Bu firmaya ait bir gider türü seçin.']);
            }

            return DB::table('expenses')->insertGetId($this->audit($company, $data, $hash, $actor) + $this->documentReference($document));
        }, attempts: 3);
    }

    /** @param array{account_id: int, operation: string, payment_date: string, reference: ?string, amount_cents: int} $data */
    public function pay(int $company, int $expense, array $data, User $actor, ?array $document = null): void
    {
        DB::transaction(function () use ($company, $expense, $data, $actor, $document): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $data['expense_id'] = $expense;
            $hash = $this->fingerprint($data, $actor, $document);
            if ($this->retry('expense_payments', $company, $data['operation'], $hash) !== null) {
                return;
            }
            $entry = $this->entries($company)->where('expense.id', $expense)->first();
            abort_if($entry === null, 404);
            if (! $this->treasury->accounts($company)->where('id', $data['account_id'])->exists()) {
                throw ValidationException::withMessages(['account_id' => 'Bu firmaya ait bir hesap seçin.']);
            }
            if ($data['amount_cents'] > (int) $entry->amount_cents - (int) $entry->paid_cents) {
                throw ValidationException::withMessages(['amount' => 'Ödeme tutarı giderin kalan borcunu aşıyor.']);
            }
            if ($data['payment_date'] < $entry->expense_date) {
                throw ValidationException::withMessages(['payment_date' => 'Ödeme tarihi gider tarihinden önce olamaz.']);
            }
            $this->treasury->ensureAccountOpen($company, $data['account_id'], $data['payment_date']);
            DB::table('expense_payments')->insert($this->audit($company, $data, $hash, $actor) + $this->documentReference($document));
        }, attempts: 3);
    }

    private function fingerprint(array $data, User $actor, ?array $document): string
    {
        if ($document !== null) {
            $data['document'] = ['name' => $document['name'], 'digest' => $document['digest']];
        }

        return hash('sha256', json_encode([$data, $actor->id], JSON_THROW_ON_ERROR));
    }

    private function documentReference(?array $document): array
    {
        if ($document === null) {
            return [];
        }
        unset($document['digest']);

        return ['document_id' => DB::table('expense_documents')->insertGetId($document)];
    }

    private function audit(int $company, array $data, string $hash, User $actor): array
    {
        $data['operation_id'] = $data['operation'];
        unset($data['operation']);

        return $data + ['company_id' => $company, 'request_hash' => $hash, 'actor_id' => $actor->id,
            'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u')];
    }

    private function retry(string $table, int $company, string $operation, string $hash): ?int
    {
        $previous = DB::table($table)->where(['company_id' => $company, 'operation_id' => $operation])->first(['id', 'request_hash']);
        if ($previous !== null && $previous->request_hash !== $hash) {
            throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş.']);
        }

        return $previous === null ? null : (int) $previous->id;
    }
}
