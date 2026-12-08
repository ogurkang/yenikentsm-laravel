<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\OrderProductPosRefunds;
use App\Support\PosRefunds;
use App\Support\PosSettlements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PosRefundController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly PosRefunds $refunds, private readonly PosSettlements $pos) {}

    public function index(Request $request, int $company, int $receipt): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $entry = $this->pos->receipts($company)->where('pos.id', $receipt)->first();
        abort_if($entry === null, 404);
        $query = $this->refunds->forReceipt($company, $receipt);
        $allowRequest = $this->authorization->allows($user, $company, 'treasury.pos.refunds.request');
        $hasProductRefund = OrderProductPosRefunds::activeReceipt($company, $receipt)->exists();
        $canRequest = $allowRequest && ! $hasProductRefund && ! (clone $query)->where(fn ($row) => $row->whereNull('decision')->orWhere('decision', 'approved'))->exists();
        $canDecide = $this->authorization->allows($user, $company, 'treasury.pos.refunds.approve')
            && $this->authorization->allowsManager($company, (int) $user->id);
        $canConfirm = $this->authorization->allows($user, $company, 'treasury.pos.refunds.confirm');
        $entries = $query->orderByDesc('id')->cursorPaginate(10);

        return view('management.treasury.pos-refunds', compact('company', 'receipt', 'entry', 'entries', 'canRequest', 'canDecide', 'canConfirm', 'hasProductRefund'));
    }

    public function store(Request $request, int $company, int $receipt): RedirectResponse
    {
        $this->authorize($request, $company, 'request');
        $data = $request->validate(['operation' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:500']]);
        $this->refunds->request($company, $receipt, strtolower($data['operation']), $data['reason'], $request->user());

        return $this->redirect($company, $receipt, 'POS iade talebi kaydedildi.');
    }

    public function decide(Request $request, int $company, int $receipt, int $refund): RedirectResponse
    {
        $this->authorize($request, $company, 'approve');
        $owner = $this->authorization->authorizeManager($company, (int) $request->user()->id);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
        ], ['decision_reason.required_if' => 'Ret gerekçesini yazın.']);
        $this->refunds->decide($company, $receipt, $refund, $data['decision'], $data['decision_reason'] ?? null, $request->user(), $owner);

        return $this->redirect($company, $receipt, 'İade kararı kaydedildi.');
    }

    public function confirm(Request $request, int $company, int $receipt, int $refund): RedirectResponse
    {
        $this->authorize($request, $company, 'confirm');
        $data = BusinessDate::validate($request, [
            'confirmed_on' => ['required', BusinessDate::STORAGE_RULE, 'before_or_equal:'.now('Europe/Istanbul')->toDateString()],
            'provider_reference' => ['required', 'regex:/^[A-Z0-9._-]{1,64}$/iD'],
        ]);
        $this->refunds->confirm($company, $receipt, $refund, $data['confirmed_on'], strtoupper($data['provider_reference']), $request->user());

        return $this->redirect($company, $receipt, 'Sağlayıcı teyidi ve POS iade kaydı işlendi.');
    }

    private function authorize(Request $request, int $company, string $action): void
    {
        $this->authorization->authorize($request->user(), $company, 'treasury.view');
        $this->authorization->authorize($request->user(), $company, 'treasury.pos.refunds.'.$action);
    }

    private function redirect(int $company, int $receipt, string $message): RedirectResponse
    {
        return redirect()->route('treasury.pos.refunds.index', [$company, $receipt])->with('status', $message);
    }
}
