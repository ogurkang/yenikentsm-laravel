<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\OrderProductPosRefunds;
use App\Support\OrderProductReturnCredits;
use App\Support\OrderProductReturns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class OrderProductPosRefundController extends Controller
{
    public function __construct(
        private readonly CompanyAuthorization $authorization,
        private readonly OrderProductPosRefunds $refunds,
        private readonly OrderProductReturnCredits $credits,
        private readonly OrderProductReturns $returns,
    ) {}

    public function index(Request $request, int $company, int $customer, int $order, int $returnId): View
    {
        $this->authorize($request, $company, $customer, $order);
        $item = $this->returns->history($company, $order)->where('product_return.id', $returnId)
            ->first(['product_return.*', 'ordered.product_name', 'delivery.id as delivery_id', 'line.quantity as delivered_quantity', 'line.gross_cents as line_gross_cents']);
        abort_if($item === null, 404);
        $user = $request->user();
        $canApprove = $this->authorization->allows($user, $company, 'customers.orders.returns.pos.approve')
            && $this->authorization->allowsManager($company, (int) $user->id);
        $canConfirm = $this->authorization->allows($user, $company, 'treasury.pos.refunds.confirm');
        $history = DB::table('order_product_pos_refunds as refund')
            ->join('customer_pos_receipts as receipt', 'receipt.id', '=', 'refund.customer_pos_receipt_id')
            ->leftJoin('order_product_return_credits as credit', 'credit.id', '=', 'refund.credit_id')
            ->where(['refund.company_id' => $company, 'refund.order_product_return_id' => $returnId])
            ->select('refund.*', 'refund.id as refund_id', 'receipt.transaction_reference', 'receipt.terminal', 'credit.credited_on', 'credit.actor_name as confirmer_name')
            ->orderByDesc('refund_id')->cursorPaginate(10)->withQueryString();
        $hasActive = DB::table('order_product_pos_refunds')->where('order_product_return_id', $returnId)->whereNull('cancelled_at')->exists();
        $hasCredit = DB::table('order_product_return_credits')->where('order_product_return_id', $returnId)->exists();
        $canStart = $canApprove && $item->decision === 'approved' && ! $hasActive && ! $hasCredit;
        $quote = $canStart ? $this->credits->quote($company, $customer, $order, $item, now('Europe/Istanbul')->toDateString()) : null;
        $receipts = $quote && $quote['payout'] > 0
            ? $this->refunds->eligibleReceipts($company, (int) $item->delivery_id, $quote['payout'])->orderByDesc('id')->cursorPaginate(10, ['*'], 'receipt_cursor')->withQueryString()
            : null;

        return view('management.customers.order-product-pos', compact('company', 'customer', 'order', 'returnId', 'item', 'history', 'canApprove', 'canConfirm', 'canStart', 'quote', 'receipts'));
    }

    public function approve(Request $request, int $company, int $customer, int $order, int $returnId): RedirectResponse
    {
        $this->authorize($request, $company, $customer, $order);
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'customers.orders.returns.pos.approve');
        $owner = $this->authorization->authorizeManager($company, (int) $user->id);
        $data = $request->validate([
            'pos_receipt' => ['required', 'integer', 'min:1'], 'expected_cents' => ['required', 'integer', 'min:1'],
            'expected_payout' => ['sometimes', 'integer', 'min:1'],
            'operation' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:500'],
        ]);
        $this->refunds->approve($company, $customer, $order, $returnId, [
            'receipt' => (int) $data['pos_receipt'], 'amount' => (int) $data['expected_cents'],
            'payout' => (int) ($data['expected_payout'] ?? $data['expected_cents']),
            'operation' => strtolower($data['operation']), 'reason' => $data['reason'],
        ], $user, $owner);

        return $this->redirect($company, $customer, $order, $returnId, 'POS iadesi onaylandı. Sağlayıcı teyidi bekleniyor.');
    }

    public function confirm(Request $request, int $company, int $customer, int $order, int $returnId, int $posRefund): RedirectResponse
    {
        $this->authorize($request, $company, $customer, $order);
        $this->authorization->authorize($request->user(), $company, 'treasury.pos.refunds.confirm');
        $data = BusinessDate::validate($request, [
            'confirmed_on' => ['required', BusinessDate::STORAGE_RULE, 'before_or_equal:'.now('Europe/Istanbul')->toDateString()],
            'provider_reference' => ['required', 'regex:/^[A-Z0-9._-]{1,64}$/iD'],
        ]);
        $this->refunds->confirm($company, $customer, $order, $returnId, $posRefund, $data['confirmed_on'], strtoupper($data['provider_reference']), $request->user());

        return $this->redirect($company, $customer, $order, $returnId, 'Sağlayıcı teyidi ve POS iadesi kaydedildi.');
    }

    public function cancel(Request $request, int $company, int $customer, int $order, int $returnId, int $posRefund): RedirectResponse
    {
        $this->authorize($request, $company, $customer, $order);
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'customers.orders.returns.pos.approve');
        $this->authorization->authorizeManager($company, (int) $user->id);
        $data = $request->validate(['cancellation_reason' => ['required', 'string', 'max:500']]);
        $this->refunds->cancel($company, $customer, $order, $returnId, $posRefund, $data['cancellation_reason'], $user);

        return $this->redirect($company, $customer, $order, $returnId, 'POS iade onayı iptal edildi.');
    }

    private function authorize(Request $request, int $company, int $customer, int $order): void
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        abort_unless(DB::table('orders')->where(['company_id' => $company, 'customer_id' => $customer, 'id' => $order])->exists(), 404);
    }

    private function redirect(int $company, int $customer, int $order, int $returnId, string $message): RedirectResponse
    {
        return redirect()->route('customers.orders.returns.pos.index', [$company, $customer, $order, $returnId])->with('status', $message);
    }
}
