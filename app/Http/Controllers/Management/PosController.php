<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\PosSettlements;
use App\Support\Treasury;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PosController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly PosSettlements $pos, private readonly Treasury $treasury) {}

    public function index(Request $request, int $company): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $canSettle = $this->authorization->allows($user, $company, 'treasury.pos.settle');
        $banks = $canSettle ? $this->treasury->accounts($company)->where('method', 'bank')->orderBy('name')->get(['id', 'name']) : collect();
        $pendingOnly = $request->boolean('bekleyen');
        $query = $this->pos->receipts($company);
        $pending = $this->pos->pending(clone $query);
        $pendingCents = $this->pos->pendingCents($pending);
        $entries = ($pendingOnly ? $pending : $query)->orderByDesc('receipt_id')->cursorPaginate(10)->withQueryString();

        return view('management.treasury.pos', compact('company', 'canSettle', 'banks', 'pendingOnly', 'pendingCents', 'entries'));
    }

    public function settle(Request $request, int $company, int $receipt): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'treasury.view');
        $this->authorization->authorize($request->user(), $company, 'treasury.pos.settle');
        $data = BusinessDate::validate($request, [
            'bank_account_id' => ['required', 'integer', 'min:1'],
            'settled_on' => ['required', BusinessDate::STORAGE_RULE, 'before_or_equal:'.now('Europe/Istanbul')->toDateString()],
            'commission' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        $this->pos->settle($company, $receipt, [
            'bank_account_id' => (int) $data['bank_account_id'], 'settled_on' => $data['settled_on'],
            'commission_cents' => BigDecimal::of(str_replace(',', '.', $data['commission']))->multipliedBy(100)->toInt(),
            'reference' => $data['reference'] ?? null,
        ], $request->user());

        return redirect()->route('treasury.pos.index', $company)->with('status', 'POS tutarının banka geçişi kaydedildi.');
    }
}
