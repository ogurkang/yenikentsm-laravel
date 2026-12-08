<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\TreasuryCashCounts;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class TreasuryCashCountController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly TreasuryCashCounts $counts) {}

    public function index(Request $request, int $company, int $account): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $fund = $this->counts->cashAccount($company, $account);
        $entries = $this->counts->entries($company, $account)->orderByDesc('id')->cursorPaginate(10);
        $canRecord = $this->authorization->allows($user, $company, 'treasury.cash_counts.create');
        $canDecide = $this->authorization->allows($user, $company, 'treasury.cash_counts.approve');
        $operation = (string) Str::uuid();

        return view('management.treasury.cash-counts', compact('company', 'fund', 'entries', 'canRecord', 'canDecide', 'operation'));
    }

    public function store(Request $request, int $company, int $account): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $this->authorization->authorize($user, $company, 'treasury.cash_counts.create');
        $data = BusinessDate::validate($request, [
            'operation' => ['required', 'uuid'],
            'count_date' => ['required', BusinessDate::STORAGE_RULE, 'before_or_equal:'.now('Europe/Istanbul')->toDateString()],
            'counted' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $counted = BigDecimal::of(str_replace(',', '.', $data['counted']))->multipliedBy(100)->toBigInteger()->toInt();
        $this->counts->record($company, $account, strtolower($data['operation']), $data['count_date'], $counted, $data['reason'] ?? null, $user);

        return redirect()->route('treasury.cash_counts.index', [$company, $account])->with('status', 'Kasa sayımı kaydedildi.');
    }

    public function decide(Request $request, int $company, int $account, int $count): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'treasury.view');
        $this->authorization->authorize($user, $company, 'treasury.cash_counts.approve');
        $owner = $this->authorization->authorizeManager($company, (int) $user->id);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
        ], ['decision_reason.required_if' => 'Ret gerekçesini yazın.']);
        $this->counts->decide($company, $account, $count, $data['decision'], $data['decision_reason'] ?? null, $user, $owner);

        return redirect()->route('treasury.cash_counts.index', [$company, $account])->with('status', 'Kasa sayımı kararı kaydedildi.');
    }
}
