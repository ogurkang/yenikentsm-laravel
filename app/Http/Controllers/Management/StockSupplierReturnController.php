<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\StockSupplierReturns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class StockSupplierReturnController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly StockSupplierReturns $returns) {}

    public function index(Request $request, int $company, int $warehouse, int $purchase): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $document = DB::table('stock_purchases')->where(['company_id' => $company, 'warehouse_id' => $warehouse, 'id' => $purchase])->value('document_number');
        abort_if($document === null, 404);
        $canCreate = $this->authorization->allows($user, $company, 'stock.supplier_returns.create');
        $canDecide = $this->authorization->allows($user, $company, 'stock.supplier_returns.approve');
        $operation = (string) Str::uuid();
        $lines = DB::table('stock_purchase_lines as line')
            ->join('stock_movements as receipt', 'receipt.id', '=', 'line.movement_id')
            ->join('products as product', 'product.id', '=', 'receipt.product_id')
            ->where('line.purchase_id', $purchase)->orderBy('receipt.id')->select('receipt.id', 'receipt.quantity', 'product.name')
            ->selectSub(DB::table('stock_supplier_returns as entry')->whereColumn('entry.purchase_id', 'line.purchase_id')
                ->whereColumn('entry.receipt_movement_id', 'line.movement_id')->where('entry.decision', 'approved')
                ->selectRaw('COALESCE(SUM(entry.quantity), 0)'), 'returned_quantity')->get();
        $selected = $request->integer('iade');
        $returns = DB::table('stock_supplier_returns as entry')
            ->join('stock_movements as receipt', 'receipt.id', '=', 'entry.receipt_movement_id')
            ->join('products as product', 'product.id', '=', 'receipt.product_id')
            ->join('users as requester', 'requester.id', '=', 'entry.requested_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'entry.decided_by')
            ->leftJoin('stock_movements as issue', 'issue.id', '=', 'entry.movement_id')
            ->where('entry.purchase_id', $purchase)
            ->when($selected > 0, fn ($query) => $query->where('entry.id', $selected))
            ->select('entry.*', 'product.name as product_name', 'requester.name as requester_name', 'reviewer.name as reviewer_name', 'issue.cost')
            ->orderByDesc('entry.id')->cursorPaginate(10)->withQueryString();

        return view('management.stock.supplier-returns', compact('company', 'warehouse', 'purchase', 'document', 'canCreate', 'canDecide', 'operation', 'lines', 'returns', 'selected'));
    }

    public function store(Request $request, int $company, int $warehouse, int $purchase): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $this->authorization->authorize($user, $company, 'stock.supplier_returns.create');
        $data = $request->validate([
            'receipt_movement_id' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'uuid'],
            'quantity' => ['required', 'integer', 'between:1,1000000000'],
            'reason' => ['required', 'string', 'max:500'],
        ], ['reason.required' => 'Tedarikçi iadesi için gerekçe yazın.']);
        $this->returns->submit($company, $warehouse, $purchase, (int) $data['receipt_movement_id'],
            $data['operation'], (int) $data['quantity'], $data['reason'], (int) $user->getKey());

        return redirect()->route('stock.supplier_returns.index', [$company, $warehouse, $purchase])->with('status', 'Tedarikçi iadesi onaya gönderildi.');
    }

    public function decide(Request $request, int $company, int $warehouse, int $purchase, int $return): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $this->authorization->authorize($user, $company, 'stock.supplier_returns.approve');
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
        ], ['decision_reason.required_if' => 'Ret gerekçesini yazın.']);
        $this->returns->decide($company, $warehouse, $purchase, $return, $data['decision'], $data['decision_reason'] ?? null, (int) $user->getKey());

        return redirect()->route('stock.supplier_returns.index', [$company, $warehouse, $purchase])->with('status', 'Tedarikçi iadesi kararı kaydedildi.');
    }
}
