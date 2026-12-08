<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\CollectionAllocations;
use App\Support\CustomerAccount;
use App\Support\PosRefunds;
use App\Support\Treasury;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class CustomerAccountController extends Controller
{
    private const AMOUNT = 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D';

    public function __construct(private readonly CompanyAuthorization $authorization, private readonly CustomerAccount $account, private readonly Treasury $treasury, private readonly CollectionAllocations $allocations) {}

    public function show(Request $request, int $company, int $customer): View
    {
        $this->authorize($request, $company);
        $name = DB::table('customers')->where(['company_id' => $company, 'id' => $customer])->value('name');
        abort_if($name === null, 404);
        $user = $request->user();
        $hasOpening = $this->account->opening($company, $customer)->exists();
        $canOpen = $this->authorization->allows($user, $company, 'customers.openings.create') && ! $hasOpening;
        $canCollect = $this->authorization->allows($user, $company, 'customers.collections.create');
        $canCollectPos = $this->authorization->allows($user, $company, 'customers.pos.create') && $canCollect;
        $funds = $canCollect ? $this->treasury->accounts($company)->orderBy('name')->get(['id', 'name', 'method']) : collect();
        $openingOperation = (string) Str::uuid();
        $collectionOperation = (string) Str::uuid();
        [$entries, $summary] = DB::transaction(fn (): array => [
            $this->account->entries($company, $customer)->orderByDesc('effective_date')->orderByDesc('recorded_at')
                ->orderByDesc('kind')->orderByDesc('id')->cursorPaginate(10),
            $this->account->summary($company, $customer),
        ]);

        $canSelectOrder = $canCollect && $this->authorization->allows($user, $company, 'customers.orders.view');
        $selectedOrder = $canSelectOrder ? max(0, $request->integer('order')) : 0;
        $collectionIds = $entries->where('kind', 'collection')->pluck('id')->all();
        $collectionAllocations = $this->allocations->history($company, $customer, $collectionIds);
        $refundedCollections = PosRefunds::confirmedCollections()->whereIn('receipt.customer_collection_id', $collectionIds)
            ->pluck('receipt.customer_collection_id')->flip();
        $collectionPayments = $this->account->paymentHistory($company, $customer, $collectionIds);

        $availableAdvance = $this->allocations->availableAdvance($company, $customer, now('Europe/Istanbul')->toDateString());
        $canApplyAdvance = $availableAdvance !== '0' && $this->authorization->allows($user, $company, 'customers.advances.apply');
        $canSelectAdvanceOrder = $canApplyAdvance && $this->authorization->allows($user, $company, 'customers.orders.view');
        $advanceHistory = $this->allocations->advanceHistory($company, $customer, $entries->where('kind', 'advance_application')->pluck('id')->all());

        return view('management.customers.account', compact('company', 'customer', 'name', 'canOpen', 'canCollect', 'canCollectPos', 'funds',
            'openingOperation', 'collectionOperation', 'entries', 'summary', 'hasOpening', 'canSelectOrder', 'selectedOrder', 'collectionAllocations', 'collectionPayments', 'refundedCollections', 'availableAdvance', 'canApplyAdvance', 'canSelectAdvanceOrder', 'advanceHistory'));
    }

    public function opening(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->authorize($request, $company, 'customers.openings.create');
        $data = BusinessDate::validate($request, [
            'opening_operation' => ['required', 'uuid'],
            'opening_amount' => ['required', self::AMOUNT],
            'opening_date' => $this->dateRules(),
            'opening_side' => ['required', 'in:debt,credit'],
            'opening_reason' => ['required', 'string', 'max:500'],
        ], bag: 'opening');
        $amount = $this->cents($data['opening_amount']);
        try {
            $this->account->recordOpening($company, $customer, [
                'operation_id' => strtolower($data['opening_operation']), 'signed_cents' => $data['opening_side'] === 'debt' ? $amount : -$amount,
                'opening_date' => $data['opening_date'], 'reason' => $data['opening_reason'],
            ], $request->user());
        } catch (ValidationException $exception) {
            throw $exception->errorBag('opening');
        }

        return redirect()->route('customers.account', [$company, $customer])->with('status', 'Müşteri açılış bakiyesi kaydedildi.');
    }

    public function collect(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->authorize($request, $company, 'customers.collections.create');
        $data = BusinessDate::validate($request, [
            'collection_operation' => ['required', 'uuid'],
            'account_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', self::AMOUNT],
            'payments' => ['sometimes', 'array', 'list', 'max:4'],
            'payments.*' => ['array:account_id,amount'],
            'payments.*.account_id' => ['nullable', 'required_with:payments.*.amount', 'integer', 'min:1'],
            'payments.*.amount' => ['nullable', 'required_with:payments.*.account_id', self::AMOUNT],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'collection_date' => $this->dateRules(),
            'reference' => ['nullable', 'string', 'max:100'],
        ], bag: 'collection');
        $order = isset($data['order_id']) ? (int) $data['order_id'] : null;
        if ($order !== null) {
            $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        }
        $additional = [];
        foreach ($data['payments'] ?? [] as $payment) {
            if (isset($payment['account_id'])) {
                $additional[] = ['account_id' => (int) $payment['account_id'], 'amount_cents' => $this->cents($payment['amount'])];
            }
        }
        try {
            $this->account->collect($company, $customer, [
                'operation_id' => strtolower($data['collection_operation']), 'amount_cents' => $this->cents($data['amount']),
                'account_id' => (int) $data['account_id'], 'collection_date' => $data['collection_date'], 'reference' => $data['reference'] ?? null,
            ], $request->user(), $order, $additional);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('collection');
        }

        return redirect()->route('customers.account', [$company, $customer])->with('status', 'Müşteri tahsilatı kaydedildi.');
    }

    public function collectPos(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->authorize($request, $company, 'customers.collections.create');
        $this->authorization->authorize($request->user(), $company, 'customers.pos.create');
        $data = BusinessDate::validate($request, [
            'pos_operation' => ['required', 'uuid'],
            'pos_amount' => ['required', self::AMOUNT],
            'pos_order_id' => ['nullable', 'integer', 'min:1'],
            'pos_date' => $this->dateRules(),
            'pos_terminal' => ['required', 'regex:/^[A-Z0-9._-]{1,32}$/iD'],
            'pos_reference' => ['required', 'regex:/^[A-Z0-9._-]{1,64}$/iD'],
        ], bag: 'pos');

        $order = isset($data['pos_order_id']) ? (int) $data['pos_order_id'] : null;
        if ($order !== null) {
            $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        }
        try {
            $this->account->collectPos($company, $customer, [
                'operation_id' => strtolower($data['pos_operation']), 'amount_cents' => $this->cents($data['pos_amount']),
                'collection_date' => $data['pos_date'], 'reference' => $data['pos_reference'],
            ], $request->user(), $data['pos_terminal'], $order);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('pos');
        }

        return redirect()->route('customers.account', [$company, $customer])->with('status', 'POS tahsilatı kaydedildi.');
    }

    public function applyAdvance(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->authorize($request, $company, 'customers.advances.apply');
        $data = BusinessDate::validate($request, [
            'advance_operation' => ['required', 'uuid'],
            'advance_amount' => ['required', self::AMOUNT],
            'advance_date' => $this->dateRules(),
            'advance_order_id' => ['nullable', 'integer', 'min:1'],
        ], bag: 'advance');
        $order = isset($data['advance_order_id']) ? (int) $data['advance_order_id'] : null;
        if ($order !== null) {
            $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        }
        try {
            $this->account->applyAdvance($company, $customer, [
                'operation_id' => strtolower($data['advance_operation']), 'amount_cents' => $this->cents($data['advance_amount']),
                'applied_on' => $data['advance_date'], 'order_id' => $order,
            ], $request->user());
        } catch (ValidationException $exception) {
            throw $exception->errorBag('advance');
        }

        return redirect()->route('customers.account', [$company, $customer])->with('status', 'Tahsilat avansı satışa mahsup edildi.');
    }

    private function authorize(Request $request, int $company, ?string $permission = null): void
    {
        foreach (array_filter(['customers.view', 'customers.account.view', $permission]) as $rule) {
            $this->authorization->authorize($request->user(), $company, $rule);
        }
    }

    private function dateRules(): array
    {
        return ['required', BusinessDate::STORAGE_RULE, 'before_or_equal:'.now('Europe/Istanbul')->toDateString()];
    }

    private function cents(string $amount): int
    {
        return BigDecimal::of(str_replace(',', '.', $amount))->multipliedBy(100)->toBigInteger()->toInt();
    }
}
