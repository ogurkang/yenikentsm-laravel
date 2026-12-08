<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\StockCounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class StockCountController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly StockCounts $stockCounts) {}

    public function index(Request $request, int $company, int $warehouse): View
    {
        $this->authorization->authorize($request->user(), $company, 'stock.view');
        $name = $this->warehouseName($company, $warehouse);
        $counts = DB::table('stock_counts as count')
            ->join('products as product', 'product.id', '=', 'count.product_id')
            ->join('users as counter', 'counter.id', '=', 'count.counted_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'count.decided_by')
            ->leftJoin('stock_movements as movement', 'movement.id', '=', 'count.movement_id')
            ->where('count.company_id', $company)->where('count.warehouse_id', $warehouse)
            ->select('count.*', 'product.name as product_name', 'counter.name as counter_name', 'reviewer.name as reviewer_name', 'movement.cost as adjustment_cost')
            ->orderByDesc('count.id')->cursorPaginate(10);
        $operation = (string) Str::uuid();

        return view('management.stock.counts', compact('company', 'warehouse', 'name', 'counts', 'operation'));
    }

    public function store(Request $request, int $company, int $warehouse): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $this->authorization->authorize($user, $company, 'stock.counts.create');
        $this->warehouseName($company, $warehouse);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $company)],
            'counted_quantity' => ['required', 'integer', 'between:0,1000000000'],
            'operation' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], ['product_id.exists' => 'Bu firmaya ait bir ürün Sıra No girin.']);

        $this->stockCounts->submit($company, $warehouse, (int) $data['product_id'], $data['operation'],
            (int) $data['counted_quantity'], $data['reason'] ?? null, (int) $user->getKey());

        return redirect()->route('stock.counts.index', [$company, $warehouse])->with('status', 'Sayım kaydedildi.');
    }

    public function decide(Request $request, int $company, int $warehouse, int $count): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $this->authorization->authorize($user, $company, 'stock.counts.approve');
        $data = $request->validateWithBag('decision', [
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
            'unit_cost' => ['exclude_unless:decision,approved', 'nullable', 'regex:/^[0-9]{1,6}(?:[.,][0-9]{1,6})?$/D'],
        ], [
            'decision_reason.required_if' => 'Ret gerekçesini yazın.',
            'unit_cost.regex' => 'Birim maliyeti en fazla altı ondalık basamakla girin.',
        ]);
        $cost = isset($data['unit_cost']) ? str_replace(',', '.', $data['unit_cost']) : null;
        try {
            $this->stockCounts->decide($company, $warehouse, $count, $data['decision'], $data['decision_reason'] ?? null, $cost, (int) $user->getKey());
        } catch (ValidationException $exception) {
            throw $exception->errorBag('decision');
        }

        return redirect()->route('stock.counts.index', [$company, $warehouse])->with('status', 'Sayım kararı kaydedildi.');
    }

    private function warehouseName(int $company, int $warehouse): string
    {
        $name = DB::table('warehouses')->where('company_id', $company)->where('id', $warehouse)->value('name');
        abort_if($name === null, 404);

        return $name;
    }
}
