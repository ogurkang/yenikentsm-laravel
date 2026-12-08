<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\SupplierAccount;
use App\Support\SupplierPayments;
use App\Support\Treasury;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class SupplierController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'suppliers.view');
        $suppliers = DB::table('suppliers')->where('company_id', $company)->orderByDesc('id')->cursorPaginate(10);
        $canViewAccount = $this->authorization->allows($request->user(), $company, 'suppliers.account.view');
        $canImportOpenings = $canViewAccount && $this->authorization->allows($request->user(), $company, 'suppliers.openings.create');

        return view('management.suppliers.index', compact('company', 'suppliers', 'canViewAccount', 'canImportOpenings'));
    }

    public function account(Request $request, int $company, int $supplier, SupplierAccount $account, Treasury $treasury): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'suppliers.view');
        $this->authorization->authorize($user, $company, 'suppliers.account.view');
        $name = DB::table('suppliers')->where(['company_id' => $company, 'id' => $supplier])->value('name');
        abort_if($name === null, 404);
        $canViewStock = $this->authorization->allows($user, $company, 'stock.view');
        $canRecordPayment = $this->authorization->allows($user, $company, 'suppliers.payments.create');
        $canApplyAdvance = $this->authorization->allows($user, $company, 'suppliers.advances.apply');
        $treasuryAccounts = $canRecordPayment && $this->authorization->allows($user, $company, 'treasury.payments.link')
            ? $treasury->accounts($company)->orderBy('method')->orderBy('name')->get(['id', 'name', 'method']) : collect();
        $operation = (string) Str::uuid();
        $advanceOperation = (string) Str::uuid();
        $openingOperation = (string) Str::uuid();
        $hasOpening = $account->hasOpening($company, $supplier);
        $canOpen = $this->authorization->allows($user, $company, 'suppliers.openings.create') && ! $hasOpening;

        [$entries, $summary] = DB::transaction(function () use ($account, $company, $supplier): array {
            $entries = $account->entries($company, $supplier)->orderByDesc('recorded_at')->orderByDesc('kind')->orderByDesc('id')->cursorPaginate(10);
            $account->fillAmounts($company, $supplier, $entries);

            return [$entries, $account->summary($company, $supplier)];
        });

        return view('management.suppliers.account', compact('company', 'supplier', 'name', 'entries', 'summary', 'canViewStock',
            'canRecordPayment', 'operation', 'canApplyAdvance', 'advanceOperation', 'treasuryAccounts', 'canOpen', 'openingOperation', 'hasOpening'));
    }

    public function recordOpening(Request $request, int $company, int $supplier, SupplierAccount $account, Treasury $treasury): RedirectResponse
    {
        $user = $request->user();
        foreach (['suppliers.view', 'suppliers.account.view', 'suppliers.openings.create'] as $permission) {
            $this->authorization->authorize($user, $company, $permission);
        }
        $data = BusinessDate::validate($request, [
            'opening_operation' => ['required', 'uuid'],
            'opening_amount' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'opening_date' => ['required', BusinessDate::STORAGE_RULE, 'before_or_equal:'.now('Europe/Istanbul')->toDateString()],
            'opening_side' => ['required', 'in:debt,credit'],
            'opening_reason' => ['required', 'string', 'max:500'],
        ], bag: 'opening');
        $cents = BigDecimal::of(str_replace(',', '.', $data['opening_amount']))->multipliedBy(100)->toBigInteger()->toInt();
        if ($cents === 0) {
            throw ValidationException::withMessages(['opening_amount' => 'Açılış tutarı sıfırdan büyük olmalıdır.'])->errorBag('opening');
        }
        try {
            $account->recordOpening($company, $supplier, strtolower($data['opening_operation']), $data['opening_side'] === 'debt' ? $cents : -$cents,
                $data['opening_date'], $data['opening_reason'], $user, $treasury);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('opening');
        }

        return redirect()->route('suppliers.account', [$company, $supplier])->with('status', 'Tedarikçi açılış bakiyesi kaydedildi.');
    }

    public function recordPayment(Request $request, int $company, int $supplier, SupplierPayments $payments): RedirectResponse
    {
        $user = $request->user();
        foreach (['suppliers.view', 'suppliers.account.view', 'suppliers.payments.create'] as $permission) {
            $this->authorization->authorize($user, $company, $permission);
        }
        $data = BusinessDate::validate($request, [
            'operation' => ['required', 'uuid'],
            'amount' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'payment_date' => ['required', BusinessDate::STORAGE_RULE],
            'method' => ['required', 'in:cash,bank'],
            'reference' => ['nullable', 'string', 'max:100'],
            'purchase_id' => ['nullable', 'integer', 'min:1'],
            'treasury_account_id' => ['nullable', 'integer', 'min:1'],
        ], ['amount.regex' => 'Ödeme tutarını en fazla iki ondalık basamakla girin.']);
        $payment = [
            'operation' => strtolower($data['operation']),
            'amount' => (string) BigDecimal::of(str_replace(',', '.', $data['amount']))->toScale(2),
            'payment_date' => $data['payment_date'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
            'purchase_id' => isset($data['purchase_id']) ? (int) $data['purchase_id'] : null,
        ];
        if (isset($data['treasury_account_id'])) {
            $this->authorization->authorize($user, $company, 'treasury.payments.link');
            $payment['treasury_account_id'] = (int) $data['treasury_account_id'];
        }
        $payments->record($company, $supplier, $payment, $user);

        return redirect()->route('suppliers.account', [$company, $supplier])->with('status', 'Tedarikçi ödemesi kaydedildi.');
    }

    public function applyAdvance(Request $request, int $company, int $supplier, SupplierPayments $payments): RedirectResponse
    {
        $user = $request->user();
        foreach (['suppliers.view', 'suppliers.account.view', 'suppliers.advances.apply'] as $permission) {
            $this->authorization->authorize($user, $company, $permission);
        }
        $data = $request->validateWithBag('advance', [
            'advance_operation' => ['required', 'uuid'],
            'advance_amount' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'advance_purchase_id' => ['nullable', 'integer', 'min:1'],
            'advance_note' => ['nullable', 'string', 'max:500'],
        ], ['advance_amount.regex' => 'Mahsup tutarını en fazla iki ondalık basamakla girin.']);
        try {
            $payments->applyAdvance($company, $supplier, [
                'operation' => strtolower($data['advance_operation']),
                'amount' => (string) BigDecimal::of(str_replace(',', '.', $data['advance_amount']))->toScale(2),
                'purchase_id' => isset($data['advance_purchase_id']) ? (int) $data['advance_purchase_id'] : null,
                'note' => $data['advance_note'] ?? null,
            ], $user);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('advance');
        }

        return redirect()->route('suppliers.account', [$company, $supplier])->with('status', 'Tedarikçi avansı mahsup edildi.');
    }

    public function form(Request $request, int $company, ?int $supplier = null): View
    {
        $this->authorization->authorize($request->user(), $company, $supplier === null ? 'suppliers.create' : 'suppliers.update');
        $entry = $supplier === null ? null : DB::table('suppliers')->where('company_id', $company)->where('id', $supplier)->first();
        abort_if($supplier !== null && $entry === null, 404);

        return view('management.suppliers.form', compact('company', 'entry'));
    }

    public function save(Request $request, int $company, ?int $supplier = null): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, $supplier === null ? 'suppliers.create' : 'suppliers.update');
        $query = DB::table('suppliers')->where('company_id', $company);
        if ($supplier !== null) {
            $query->where('id', $supplier);
            abort_unless($query->exists(), 404);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:25', 'regex:/^(?=.*[0-9])[+0-9() .-]+$/'],
            'payment_term_days' => ['nullable', 'integer', 'between:0,65535'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'active' => ['required', 'boolean'],
        ], [
            'name.required' => 'Tedarikçi adı zorunludur.',
            'phone.regex' => 'Geçerli bir telefon numarası girin.',
            'payment_term_days.integer' => 'Vade gün sayısı tam sayı olmalıdır.',
            'payment_term_days.between' => 'Vade gün sayısı 0 ile 65.535 arasında olmalıdır.',
        ]);
        $data['updated_at'] = now();

        if ($supplier === null) {
            $query->insert($data + ['company_id' => $company, 'created_at' => now()]);
        } else {
            $query->update($data);
        }

        return redirect()->route('suppliers.index', $company)->with('status', 'Tedarikçi kaydedildi.');
    }
}
