<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\Treasury;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class TreasuryController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly Treasury $treasury) {}

    public function index(Request $request, int $company): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $canCreate = $this->authorization->allows($user, $company, 'treasury.accounts.create');
        $canLink = $this->authorization->allows($user, $company, 'treasury.payments.link');
        $accountOptions = $this->treasury->accounts($company)->orderBy('method')->orderBy('name')->get(['id', 'method', 'name']);
        $selected = $request->integer('hesap');
        $unassigned = $request->boolean('eslesmemis');
        $payments = DB::table('supplier_payments as payment')->join('suppliers as supplier', 'supplier.id', '=', 'payment.supplier_id')
            ->leftJoin('supplier_payment_treasury_links as link', 'link.payment_id', '=', 'payment.id')
            ->leftJoin('treasury_accounts as account', 'account.id', '=', 'link.account_id')
            ->where('payment.company_id', $company)
            ->when($unassigned, fn ($query) => $query->whereNull('link.payment_id'))
            ->when($selected > 0 && ! $unassigned, fn ($query) => $query->where('link.account_id', $selected))
            ->select('payment.id', 'payment.amount_cents', 'payment.payment_date', 'payment.method', 'payment.reference', 'payment.actor_name',
                'supplier.name as supplier_name', 'account.name as account_name', 'link.actor_name as linked_by', 'link.recorded_at as linked_at')
            ->orderByDesc('payment.payment_date')->orderByDesc('payment.id')->cursorPaginate(10)->withQueryString();

        return view('management.treasury.index', compact('company', 'canCreate', 'canLink', 'accountOptions', 'selected', 'unassigned', 'payments'));
    }

    public function store(Request $request, int $company): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $this->authorization->authorize($user, $company, 'treasury.accounts.create');
        $data = $request->validate(['method' => ['required', 'in:cash,bank'], 'name' => ['required', 'string', 'max:120']]);
        $this->treasury->createAccount($company, $data['method'], $data['name']);

        return redirect()->route('treasury.index', $company)->with('status', 'Hesap kaydedildi.');
    }

    public function statement(Request $request, int $company, int $account): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $fund = $this->treasury->accounts($company)->where('id', $account)->first();
        abort_if($fund === null, 404);
        $canRecord = $this->authorization->allows($user, $company, 'treasury.movements.create');
        $canOpen = $this->authorization->allows($user, $company, 'treasury.openings.create');
        $accountNames = $this->treasury->accounts($company)->orderBy('name')->pluck('name', 'id');
        $operation = (string) Str::uuid();
        [$entries, $balance] = DB::transaction(fn (): array => [
            $this->treasury->statement($company, $account)->orderByDesc('movement_date')->orderByDesc('recorded_at')
                ->orderByDesc('kind')->orderByDesc('id')->cursorPaginate(10),
            $this->treasury->balance($company, $account),
        ]);

        return view('management.treasury.statement', compact('company', 'fund', 'entries', 'balance', 'accountNames', 'operation', 'canRecord', 'canOpen'));
    }

    public function recordMovement(Request $request, int $company, int $account): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $kind = $request->validate(['kind' => ['required', 'in:opening,in,out,transfer']])['kind'];
        $this->authorization->authorize($user, $company, $kind === 'opening' ? 'treasury.openings.create' : 'treasury.movements.create');
        $data = BusinessDate::validate($request, [
            'operation' => ['required', 'uuid'],
            'amount' => ['required', 'regex:/^-?[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'movement_date' => ['required', BusinessDate::STORAGE_RULE],
            'destination_id' => ['exclude_unless:kind,transfer', 'required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'max:500'],
        ]);
        $this->treasury->recordMovement($company, [
            'account_id' => $account,
            'destination_id' => isset($data['destination_id']) ? (int) $data['destination_id'] : null,
            'operation' => strtolower($data['operation']),
            'kind' => $kind,
            'amount_cents' => BigDecimal::of(str_replace(',', '.', $data['amount']))->multipliedBy(100)->toBigInteger()->toInt(),
            'movement_date' => $data['movement_date'],
            'note' => $data['note'],
        ], $user);

        return redirect()->route('treasury.statement', [$company, $account])->with('status', 'Hesap hareketi kaydedildi.');
    }

    public function link(Request $request, int $company, int $payment): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $this->authorization->authorize($user, $company, 'treasury.payments.link');
        $data = $request->validate(['treasury_account_id' => ['required', 'integer', 'min:1']]);
        $this->treasury->attach($company, $payment, (int) $data['treasury_account_id'], $user);

        return redirect()->route('treasury.index', $company)->with('status', 'Ödeme hesaba bağlandı.');
    }

    public function periods(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'treasury.view');
        $canManage = $this->authorization->allows($request->user(), $company, 'treasury.periods.manage');
        $entries = $this->treasury->periods($company)->orderByDesc('id')->cursorPaginate(10);
        $operation = (string) Str::uuid();

        return view('management.treasury.periods', compact('company', 'canManage', 'entries', 'operation'));
    }

    public function changePeriod(Request $request, int $company): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $this->authorization->authorize($user, $company, 'treasury.periods.manage');
        $this->authorization->authorizeManager($company, (int) $user->id);
        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'action' => ['required', 'in:closed,opened'],
            'operation' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $this->treasury->changePeriod($company, $data['period'], $data['action'], strtolower($data['operation']), $data['reason'], $user);

        return redirect()->route('treasury.periods.index', $company)->with('status', 'Dönem durumu kaydedildi.');
    }

    public function corrections(Request $request, int $company, int $account): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $fund = $this->treasury->accounts($company)->where('id', $account)->first();
        abort_if($fund === null, 404);
        $entries = $this->treasury->corrections($company, $account)->select('correction.*')->orderByDesc('correction.id')->cursorPaginate(10);
        $canRequest = $this->authorization->allows($user, $company, 'treasury.openings.correct');
        $canDecide = $this->authorization->allows($user, $company, 'treasury.openings.approve');
        $operation = (string) Str::uuid();

        return view('management.treasury.corrections', compact('company', 'fund', 'entries', 'canRequest', 'canDecide', 'operation'));
    }

    public function requestCorrection(Request $request, int $company, int $account): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $this->authorization->authorize($user, $company, 'treasury.openings.correct');
        abort_unless($this->treasury->accounts($company)->where('id', $account)->exists(), 404);
        $data = $request->validate([
            'target' => ['required', 'regex:/^-?[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'operation' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $target = BigDecimal::of(str_replace(',', '.', $data['target']))->multipliedBy(100)->toBigInteger()->toInt();
        $this->treasury->requestCorrection($company, $account, strtolower($data['operation']), $target, $data['reason'], $user);

        return redirect()->route('treasury.corrections.index', [$company, $account])->with('status', 'Açılış düzeltmesi onaya gönderildi.');
    }

    public function decideCorrection(Request $request, int $company, int $account, int $correction): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $this->authorization->authorize($user, $company, 'treasury.openings.approve');
        $owner = $this->authorization->authorizeManager($company, (int) $user->id);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
        ], ['decision_reason.required_if' => 'Ret gerekçesini yazın.']);
        $this->treasury->decideCorrection($company, $account, $correction, $data['decision'], $data['decision_reason'] ?? null, $user, $owner);

        return redirect()->route('treasury.corrections.index', [$company, $account])->with('status', 'Düzeltme kararı kaydedildi.');
    }
}
