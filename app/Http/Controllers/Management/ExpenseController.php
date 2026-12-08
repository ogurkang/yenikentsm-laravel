<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\ExpenseDocuments;
use App\Support\Expenses;
use App\Support\Treasury;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExpenseController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly Expenses $expenses, private readonly ExpenseDocuments $documents) {}

    public function index(Request $request, int $company): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'expenses.view');
        $entries = $this->expenses->entries($company)->orderByDesc('expense_date')->orderByDesc('expense.id')->cursorPaginate(10);
        $canRecord = $this->authorization->allows($user, $company, 'expenses.create');
        $canCreateCategory = $this->authorization->allows($user, $company, 'expenses.categories.create');
        $categories = $canRecord ? $this->expenses->categories($company)->orderBy('name')->get() : collect();
        $operation = (string) Str::uuid();

        return view('management.expenses.index', compact('company', 'entries', 'canRecord', 'canCreateCategory', 'categories', 'operation'));
    }

    public function category(Request $request, int $company): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'expenses.view');
        $this->authorization->authorize($request->user(), $company, 'expenses.categories.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $this->expenses->createCategory($company, $data['name']);

        return redirect()->route('expenses.index', $company)->with('status', 'Gider türü kaydedildi.');
    }

    public function store(Request $request, int $company): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'expenses.view');
        $this->authorization->authorize($user, $company, 'expenses.create');
        $data = BusinessDate::validate($request, [
            'operation' => ['required', 'uuid'], 'category_id' => ['required', 'integer', 'min:1'],
            'expense_date' => ['required', BusinessDate::STORAGE_RULE], 'description' => ['required', 'string', 'max:500'],
            'amount' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'document' => ['nullable', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $entry = [
            'operation' => strtolower($data['operation']), 'category_id' => (int) $data['category_id'],
            'expense_date' => $data['expense_date'], 'description' => $data['description'], 'amount_cents' => $this->positiveCents($data['amount']),
        ];
        $id = $this->documents->withUpload($data['document'] ?? null, fn (?array $document): int => $this->expenses->record($company, $entry, $user, $document));

        return redirect()->route('expenses.show', [$company, $id])->with('status', 'Gider kaydedildi.');
    }

    public function show(Request $request, int $company, int $expense, Treasury $treasury): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'expenses.view');
        [$entry, $payments] = DB::transaction(function () use ($company, $expense): array {
            $entry = $this->expenses->entries($company)->where('expense.id', $expense)->first();
            abort_if($entry === null, 404);
            $payments = DB::table('expense_payments as payment')->join('treasury_accounts as account', 'account.id', '=', 'payment.account_id')
                ->where(['payment.company_id' => $company, 'payment.expense_id' => $expense])
                ->select('payment.*', 'account.name as account_name')->orderByDesc('payment.id')->cursorPaginate(10);

            return [$entry, $payments];
        });
        $canPay = $this->authorization->allows($user, $company, 'expenses.payments.create');
        $accounts = $canPay ? $treasury->accounts($company)->orderBy('name')->get(['id', 'name']) : collect();
        $operation = (string) Str::uuid();

        return view('management.expenses.show', compact('company', 'entry', 'payments', 'canPay', 'accounts', 'operation'));
    }

    public function pay(Request $request, int $company, int $expense): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'expenses.view');
        $this->authorization->authorize($user, $company, 'expenses.payments.create');
        $data = BusinessDate::validate($request, [
            'operation' => ['required', 'uuid'], 'account_id' => ['required', 'integer', 'min:1'],
            'payment_date' => ['required', BusinessDate::STORAGE_RULE], 'reference' => ['nullable', 'string', 'max:100'],
            'amount' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'document' => ['nullable', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $entry = [
            'operation' => strtolower($data['operation']), 'account_id' => (int) $data['account_id'],
            'payment_date' => $data['payment_date'], 'reference' => $data['reference'] ?? null, 'amount_cents' => $this->positiveCents($data['amount']),
        ];
        $this->documents->withUpload($data['document'] ?? null, fn (?array $document) => $this->expenses->pay($company, $expense, $entry, $user, $document));

        return redirect()->route('expenses.show', [$company, $expense])->with('status', 'Gider ödemesi kaydedildi.');
    }

    public function download(Request $request, int $company, int $expense, ?int $payment = null): StreamedResponse
    {
        $this->authorization->authorize($request->user(), $company, 'expenses.view');
        $id = $payment === null
            ? DB::table('expenses')->where(['company_id' => $company, 'id' => $expense])->value('document_id')
            : DB::table('expense_payments')->where(['company_id' => $company, 'expense_id' => $expense, 'id' => $payment])->value('document_id');

        return $this->documents->download($id === null ? null : (int) $id);
    }

    private function positiveCents(string $amount): int
    {
        $cents = BigDecimal::of(str_replace(',', '.', $amount))->multipliedBy(100)->toBigInteger()->toInt();
        if ($cents <= 0) {
            throw ValidationException::withMessages(['amount' => 'Tutar sıfırdan büyük olmalıdır.']);
        }

        return $cents;
    }
}
