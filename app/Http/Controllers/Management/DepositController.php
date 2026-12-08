<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\Deposits;
use App\Support\Orders;
use App\Support\Treasury;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class DepositController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly Deposits $deposits, private readonly Treasury $treasury, private readonly Orders $orders) {}

    public function index(Request $request, int $company, int $customer): View
    {
        $name = $this->authorize($request, $company, $customer);
        $user = $request->user();
        $canCreatePackage = $this->authorization->allows($user, $company, 'customers.deposits.packages.create');
        $canIssue = $this->authorization->allows($user, $company, 'customers.deposits.issue');
        $canReview = $this->authorization->allowsManager($company, (int) $user->id)
            && $this->authorization->allows($user, $company, 'customers.deposits.approve');
        $canLinkOrder = $this->authorization->allows($user, $company, 'customers.orders.view');
        $canReceive = $this->authorization->allows($user, $company, 'customers.deposits.receive');
        $tab = $request->query('tab') === 'returns' ? 'returns' : 'issues';
        $history = $tab === 'issues' ? $this->deposits->issueHistory($company, $customer) : $this->deposits->returnHistory($company, $customer);
        $entries = $history->orderByDesc('entry_id')->cursorPaginate(10)->appends(['tab' => $tab]);

        $packages = $canIssue || $canReceive ? $this->deposits->packages($company)->orderBy('name')->get(['id', 'name']) : collect();
        $warehouses = $canReceive ? DB::table('warehouses')->where('company_id', $company)->orderBy('name')->get(['id', 'name']) : collect();
        $funds = $canIssue ? $this->funds($company) : collect();

        return view('management.customers.deposits', compact('company', 'customer', 'name', 'canCreatePackage', 'canIssue', 'canReceive', 'canReview', 'canLinkOrder',
            'tab', 'entries', 'packages', 'warehouses', 'funds'));
    }

    public function storePackage(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->authorize($request, $company, $customer, 'packages.create');
        $data = $request->validateWithBag('package', ['package_name' => ['required', 'string', 'max:120']]);
        try {
            $this->deposits->createPackage($company, $data['package_name']);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('package');
        }

        return $this->redirect($company, $customer, 'issues', 'Ambalaj türü eklendi.');
    }

    public function issue(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->authorize($request, $company, $customer, 'issue');
        $data = BusinessDate::validate($request, $this->movementRules() + [
            'unit_price' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'account_id' => ['nullable', 'integer', 'min:1'],
        ], bag: 'issue');
        $cents = BigDecimal::of(str_replace(',', '.', $data['unit_price']))->multipliedBy(100)->toBigInteger()->toInt();
        try {
            $this->deposits->issue($company, $customer, (int) $data['package_id'], $data['operation'], (int) $data['quantity'],
                $cents, $data['date'], isset($data['account_id']) ? (int) $data['account_id'] : null, $request->user());
        } catch (ValidationException $exception) {
            throw $exception->errorBag('issue');
        }

        return $this->redirect($company, $customer, 'issues', 'Ambalaj gönderimi kaydedildi.');
    }

    public function receive(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->authorize($request, $company, $customer, 'receive');
        $data = BusinessDate::validate($request, $this->movementRules() + [
            'order_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'condition' => ['required', 'in:intact,damaged'],
            'reason' => ['nullable', 'required_if:condition,damaged', 'string', 'max:500'],
        ], ['reason.required_if' => 'Hasarlı ambalaj için gerekçe yazın.'], bag: 'receive');
        if (isset($data['order_id'])) {
            $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        }
        try {
            $this->deposits->receive($company, $customer, (int) $data['package_id'], $data['operation'], (int) $data['warehouse_id'],
                (int) $data['quantity'], $data['date'], $data['condition'] === 'damaged', $data['reason'] ?? null, $request->user(),
                isset($data['order_id']) ? (int) $data['order_id'] : null);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('receive');
        }

        return $this->redirect($company, $customer, 'returns', 'Ambalaj teslim alındı ve iade onayına gönderildi.');
    }

    public function review(Request $request, int $company, int $customer, int $returnId): View
    {
        $name = $this->authorize($request, $company, $customer, 'approve');
        $owner = $this->authorization->authorizeManager($company, (int) $request->user()->id);
        $entry = $this->deposits->returnHistory($company, $customer)->where('deposit_returns.id', $returnId)->first();
        abort_if($entry === null, 404);
        $canDecide = $entry->decision === null && ($owner || (int) $entry->received_by !== (int) $request->user()->id);
        $quote = $canDecide ? $this->deposits->quote($company, $customer, $entry) : null;
        $funds = $quote?->isPositive() ? $this->funds($company) : collect();

        $linkedOrder = $entry->order_id !== null && $this->authorization->allows($request->user(), $company, 'customers.orders.view')
            ? $this->orders->withBalance($company, $customer)->where('orders.id', $entry->order_id)->first()
            : null;
        $orderRemaining = in_array($linkedOrder?->status, Orders::OFFSET_STATUSES, true) ? (int) $linkedOrder->total_cents - (int) $linkedOrder->offset_cents - (int) $linkedOrder->collected_cents : null;
        $canOffset = $orderRemaining !== null && $quote?->isPositive() && ! $quote->isGreaterThan($orderRemaining);

        return view('management.customers.deposit-review', compact('company', 'customer', 'name', 'entry', 'canDecide', 'quote', 'funds', 'linkedOrder', 'orderRemaining', 'canOffset'));
    }

    public function decide(Request $request, int $company, int $customer, int $returnId): RedirectResponse
    {
        $this->authorize($request, $company, $customer, 'approve');
        $owner = $this->authorization->authorizeManager($company, (int) $request->user()->id);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
            'account_id' => ['exclude_unless:decision,approved', 'nullable', 'integer', 'min:1'],
            'offset' => ['exclude_unless:decision,approved', 'sometimes', 'accepted'],
            'expected_cents' => ['exclude_unless:decision,approved', 'required', 'regex:/^(?:0|[1-9][0-9]{0,17})$/D'],
        ], ['decision_reason.required_if' => 'Ret gerekçesini yazın.']);
        $offset = isset($data['offset']);
        if ($offset) {
            $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        }
        $this->deposits->decide($company, $customer, $returnId, $data['decision'], $data['decision_reason'] ?? null,
            isset($data['account_id']) ? (int) $data['account_id'] : null, $request->user(), $owner, $data['expected_cents'] ?? null, $offset);

        return $this->redirect($company, $customer, 'returns', 'İade kararı kaydedildi.');
    }

    private function authorize(Request $request, int $company, int $customer, ?string $permission = null): string
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $this->authorization->authorize($request->user(), $company, 'customers.deposits.view');
        if ($permission !== null) {
            $this->authorization->authorize($request->user(), $company, 'customers.deposits.'.$permission);
        }
        $name = DB::table('customers')->where(['company_id' => $company, 'id' => $customer])->value('name');
        abort_if($name === null, 404);

        return $name;
    }

    private function funds(int $company): Collection
    {
        return $this->treasury->accounts($company)->orderBy('method')->orderBy('name')->get(['id', 'name', 'method']);
    }

    private function movementRules(): array
    {
        return [
            'operation' => ['required', 'uuid'],
            'package_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'between:1,1000000'],
            'date' => ['required', BusinessDate::STORAGE_RULE, 'before_or_equal:'.now('Europe/Istanbul')->toDateString()],
        ];
    }

    private function redirect(int $company, int $customer, string $tab, string $message): RedirectResponse
    {
        return redirect()->route('customers.deposits.index', [$company, $customer, 'tab' => $tab])->with('status', $message);
    }
}
