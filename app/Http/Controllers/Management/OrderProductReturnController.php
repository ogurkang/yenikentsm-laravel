<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\OrderProductReturnCredits;
use App\Support\OrderProductReturns;
use App\Support\Treasury;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class OrderProductReturnController extends Controller
{
    public function __construct(
        private readonly CompanyAuthorization $authorization,
        private readonly OrderProductReturns $returns,
        private readonly OrderProductReturnCredits $credits,
        private readonly Treasury $treasury,
    ) {}

    public function index(Request $request, int $company, int $customer, int $order): View
    {
        $this->authorizeOrder($request, $company, $customer, $order);
        $user = $request->user();
        $canRequest = $this->authorization->allows($user, $company, 'customers.orders.returns.request');
        $canDecide = $this->authorization->allows($user, $company, 'customers.orders.returns.approve')
            && $this->authorization->allowsManager($company, (int) $user->id);
        $canCredit = $this->authorization->allows($user, $company, 'customers.orders.returns.credit')
            && $this->authorization->allowsManager($company, (int) $user->id);
        $canPayout = $canCredit && $this->authorization->allows($user, $company, 'customers.orders.returns.payout');
        $canOffset = $canCredit && $this->authorization->allows($user, $company, 'customers.orders.returns.offset');
        $funds = $canPayout ? $this->treasury->accounts($company)->whereIn('method', ['cash', 'bank'])
            ->orderBy('name')->get(['id', 'name', 'method']) : collect();
        $lines = $canRequest ? $this->returns->lines($company, $order)
            ->leftJoinSub($this->returns->reserved($company)->selectRaw('order_delivery_line_id, SUM(quantity) AS reserved_quantity')->groupBy('order_delivery_line_id'),
                'reserved', 'reserved.order_delivery_line_id', '=', 'line.id')
            ->join('warehouses', 'warehouses.id', '=', 'delivery.warehouse_id')
            ->whereRaw('line.quantity > COALESCE(reserved.reserved_quantity, 0)')
            ->select('line.id as line_id', 'delivery.id as delivery_id', 'ordered.product_name', 'delivery.delivered_on', 'warehouses.name as warehouse_name')
            ->selectRaw('(line.quantity - COALESCE(reserved.reserved_quantity, 0)) AS remaining')
            ->orderByDesc('line_id')->cursorPaginate(10, ['*'], 'lines_cursor')->withQueryString() : null;
        $history = $this->returns->history($company, $order)
            ->select('product_return.*', 'product_return.id as return_id', 'ordered.product_name', 'delivery.id as delivery_id',
                'line.quantity as delivered_quantity', 'line.gross_cents as line_gross_cents')
            ->orderByDesc('return_id')->cursorPaginate(10, ['*'], 'returns_cursor')->withQueryString();
        $credits = DB::table('order_product_return_credits as credit')->leftJoin('treasury_accounts as fund', 'fund.id', '=', 'credit.payout_account_id')
            ->whereIn('credit.order_product_return_id', $history->pluck('id'))->get(['credit.*', 'fund.name as fund_name'])->keyBy('order_product_return_id');
        $date = now('Europe/Istanbul')->toDateString();
        $quotes = $canCredit ? $history->getCollection()
            ->filter(fn (object $entry): bool => $entry->decision === 'approved' && ! $credits->has($entry->id))
            ->mapWithKeys(fn (object $entry): array => [$entry->id => $this->credits->quote($company, $customer, $order, $entry, $date)]) : collect();
        $movements = DB::table('order_product_return_movements as linked')
            ->join('stock_movements as movement', 'movement.id', '=', 'linked.stock_movement_id')
            ->whereIn('linked.order_product_return_id', $history->pluck('id'))->orderBy('movement.id')
            ->get(['linked.order_product_return_id', 'movement.id', 'movement.quantity'])
            ->groupBy('order_product_return_id');
        $conditions = OrderProductReturns::CONDITIONS;

        return view('management.customers.order-product-returns', compact('company', 'customer', 'order', 'canRequest', 'canDecide', 'canCredit', 'canPayout', 'canOffset', 'funds', 'lines', 'history', 'movements', 'conditions', 'credits', 'quotes'));
    }

    public function store(Request $request, int $company, int $customer, int $order): RedirectResponse
    {
        $this->authorizeOrder($request, $company, $customer, $order);
        $this->authorization->authorize($request->user(), $company, 'customers.orders.returns.request');
        $data = $request->validate([
            'operation' => ['required', 'uuid'],
            'delivery_line' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'between:1,10000'],
            'condition' => ['required', 'in:'.implode(',', array_keys(OrderProductReturns::CONDITIONS))],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $data['delivery_line'] = (int) $data['delivery_line'];
        $data['quantity'] = (int) $data['quantity'];
        $this->returns->request($company, $order, $data, $request->user());

        return redirect()->route('customers.orders.returns.index', [$company, $customer, $order])->with('status', 'Ürün iade talebi kaydedildi.');
    }

    public function decide(Request $request, int $company, int $customer, int $order, int $returnId): RedirectResponse
    {
        $this->authorizeOrder($request, $company, $customer, $order);
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'customers.orders.returns.approve');
        $owner = $this->authorization->authorizeManager($company, (int) $user->id);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
        ]);
        $this->returns->decide($company, $order, $returnId, $data['decision'], $data['decision_reason'] ?? null, $user, $owner);

        return redirect()->route('customers.orders.returns.index', [$company, $customer, $order])->with('status', 'Ürün iade kararı kaydedildi.');
    }

    public function credit(Request $request, int $company, int $customer, int $order, int $returnId): RedirectResponse
    {
        $this->authorizeOrder($request, $company, $customer, $order);
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'customers.orders.returns.credit');
        $owner = $this->authorization->authorizeManager($company, (int) $user->id);
        $rules = [
            'expected_cents' => ['required', 'integer', 'min:1'],
            'credit_reason' => ['required', 'string', 'max:500'],
            'mode' => ['sometimes', 'in:credit,payout'],
        ];
        $payout = null;
        if ($request->input('mode') === 'payout') {
            $this->authorization->authorize($user, $company, 'customers.orders.returns.payout');
            $data = $request->validate($rules + [
                'expected_payout' => ['required', 'integer', 'min:1'],
                'payout_account' => ['required', 'integer', 'min:1'],
                'payout_reference' => ['required', 'string', 'max:120'],
            ]);
            $payout = ['amount' => (int) $data['expected_payout'], 'account' => (int) $data['payout_account'], 'reference' => $data['payout_reference']];
        } else {
            $data = $request->validate($rules);
        }
        $this->credits->record($company, $customer, $order, $returnId, (int) $data['expected_cents'], $data['credit_reason'], $user, $owner, $payout);

        return redirect()->route('customers.orders.returns.index', [$company, $customer, $order])
            ->with('status', $payout === null ? 'Ürün iadesi teslimat borcundan düşüldü.' : 'Ürün iadesi ödemesi kaydedildi.');
    }

    public function offsetOptions(Request $request, int $company, int $customer, int $order, int $returnId): View
    {
        $this->authorizeOffset($request, $company, $customer, $order);
        $entry = $this->returns->history($company, $order)->where('product_return.id', $returnId)
            ->first(['product_return.*', 'ordered.product_name', 'line.quantity as delivered_quantity', 'line.gross_cents as line_gross_cents', 'delivery.id as delivery_id']);
        abort_if($entry === null, 404);
        $hasCredit = DB::table('order_product_return_credits')->where('order_product_return_id', $returnId)->exists();
        $quote = $entry->decision === 'approved' && ! $hasCredit
            ? $this->credits->quote($company, $customer, $order, $entry, now('Europe/Istanbul')->toDateString()) : null;
        $targets = $quote && $quote['payable']
            ? $this->credits->offsetTargets($company, $customer, $order, $quote['payout'])->orderByDesc('id')->cursorPaginate(10)->withQueryString()
            : null;

        return view('management.customers.order-product-offset', compact('company', 'customer', 'order', 'returnId', 'entry', 'quote', 'targets'));
    }

    public function offset(Request $request, int $company, int $customer, int $order, int $returnId): RedirectResponse
    {
        $owner = $this->authorizeOffset($request, $company, $customer, $order);
        $data = $request->validate([
            'expected_cents' => ['required', 'integer', 'min:1'],
            'expected_offset' => ['required', 'integer', 'min:1'],
            'offset_order' => ['required', 'integer', 'min:1'],
            'credit_reason' => ['required', 'string', 'max:500'],
        ]);
        $this->credits->record($company, $customer, $order, $returnId, (int) $data['expected_cents'], $data['credit_reason'], $request->user(), $owner,
            offset: ['amount' => (int) $data['expected_offset'], 'order' => (int) $data['offset_order']]);

        return redirect()->route('customers.orders.returns.index', [$company, $customer, $order])->with('status', 'Ürün iadesi yeni siparişe mahsup edildi.');
    }

    private function authorizeOffset(Request $request, int $company, int $customer, int $order): bool
    {
        $this->authorizeOrder($request, $company, $customer, $order);
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'customers.orders.returns.credit');
        $this->authorization->authorize($user, $company, 'customers.orders.returns.offset');

        return $this->authorization->authorizeManager($company, (int) $user->id);
    }

    private function authorizeOrder(Request $request, int $company, int $customer, int $order): void
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        abort_unless(DB::table('orders')->where(['company_id' => $company, 'customer_id' => $customer, 'id' => $order])->exists(), 404);
    }
}
