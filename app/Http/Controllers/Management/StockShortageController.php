<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\StockLedger;
use App\Support\StockShortages;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class StockShortageController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly StockShortages $shortages) {}

    public function index(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'stock.view');
        $shortages = DB::table('stock_shortage_requests as shortage')
            ->join('warehouses as warehouse', 'warehouse.id', '=', 'shortage.warehouse_id')
            ->join('products as product', 'product.id', '=', 'shortage.product_id')
            ->join('users as requester', 'requester.id', '=', 'shortage.requested_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'shortage.decided_by')
            ->leftJoin('users as settler', 'settler.id', '=', 'shortage.settled_by')
            ->leftJoin('stock_movements as movement', 'movement.id', '=', 'shortage.movement_id')
            ->where('shortage.company_id', $company)
            ->select('shortage.*', 'warehouse.name as warehouse_name', 'product.name as product_name', 'requester.name as requester_name',
                'reviewer.name as reviewer_name', 'settler.name as settler_name', 'movement.cost as settled_cost')
            ->orderByDesc('shortage.id')->cursorPaginate(10);

        return view('management.stock.shortages', compact('company', 'shortages'));
    }

    public function store(Request $request, int $company, int $warehouse): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $this->authorization->authorize($user, $company, 'stock.issues.create');
        abort_unless(DB::table('warehouses')->where('company_id', $company)->where('id', $warehouse)->exists(), 404);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $company)],
            'quantity' => ['required', 'integer', 'between:1,1000000000'],
            'shortage_operation' => ['required', 'uuid'],
            'shortage_reason' => ['required', 'string', 'max:500'],
        ], [
            'product_id.exists' => 'Bu firmaya ait bir ürün Sıra No girin.',
            'shortage_reason.required' => 'Eksi stok talebi için gerekçe yazın.',
        ]);

        try {
            $this->shortages->submit($company, $warehouse, (int) $data['product_id'], $data['shortage_operation'],
                (int) $data['quantity'], $data['shortage_reason'], (int) $user->getKey());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['quantity' => $exception->getMessage()]);
        }

        return redirect()->route('stock.shortages.index', $company)->with('status', 'Eksi stok talebi gönderildi.');
    }

    public function decide(Request $request, int $company, int $shortage): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $this->authorization->authorize($user, $company, 'stock.shortages.approve');
        $decision = $request->validate(['decision' => ['required', 'in:approved,rejected']])['decision'];

        try {
            $this->shortages->decide($company, $shortage, $decision, (int) $user->getKey());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['shortage' => $exception->getMessage()]);
        }

        return redirect()->route('stock.shortages.index', $company)->with('status', 'Eksi stok kararı kaydedildi.');
    }

    public function settle(Request $request, int $company, int $shortage, StockLedger $ledger): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $this->authorization->authorize($user, $company, 'stock.shortages.approve');
        $this->authorization->authorizeManager($company, (int) $user->getKey());
        try {
            $ledger->settleShortage($company, $shortage, (int) $user->getKey());
        } catch (DomainException $exception) {
            $message = $exception->getMessage() === 'Insufficient stock for FIFO allocation.'
                ? 'Kesin maliyet için FIFO stoğu henüz yeterli değil. Stok girişi yapıldıktan sonra tekrar deneyin.'
                : $exception->getMessage();
            throw ValidationException::withMessages(['shortage' => $message]);
        }

        return redirect()->route('stock.shortages.index', $company)->with('status', 'FIFO maliyeti kesinleşti.');
    }
}
