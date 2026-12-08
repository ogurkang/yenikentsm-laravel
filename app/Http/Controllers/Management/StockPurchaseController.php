<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\StockPurchases;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class StockPurchaseController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly StockPurchases $purchases) {}

    public function index(Request $request, int $company, int $warehouse): View
    {
        $this->authorization->authorize($request->user(), $company, 'stock.view');
        $name = $this->warehouseName($company, $warehouse);
        $canCreate = $this->authorization->allows($request->user(), $company, 'stock.purchases.create');
        $purchases = DB::table('stock_purchases as purchase')->join('suppliers as supplier', 'supplier.id', '=', 'purchase.supplier_id')
            ->where('purchase.company_id', $company)->where('purchase.warehouse_id', $warehouse)
            ->select('purchase.*', 'supplier.name as supplier_name')->orderByDesc('purchase.id')->cursorPaginate(10);
        $operation = (string) Str::uuid();

        return view('management.stock.purchases', compact('company', 'warehouse', 'name', 'canCreate', 'purchases', 'operation'));
    }

    public function store(Request $request, int $company, int $warehouse): RedirectResponse
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $this->authorization->authorize($user, $company, 'stock.purchases.create');
        $this->warehouseName($company, $warehouse);
        $decimal = 'regex:/^[0-9]{1,6}(?:[.,][0-9]{1,6})?$/D';
        $data = BusinessDate::validate($request, [
            'supplier_id' => ['required', 'integer', 'min:1'],
            'document_number' => ['required', 'string', 'max:100'],
            'document_date' => ['required', BusinessDate::STORAGE_RULE],
            'due_date' => ['nullable', BusinessDate::STORAGE_RULE, 'after_or_equal:document_date'],
            'operation' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'lines.*' => ['required', 'array:product_id,quantity,unit_price,unit_discount,unit_extra_cost'],
            'lines.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'between:1,1000000000'],
            'lines.*.unit_price' => ['required', $decimal],
            'lines.*.unit_discount' => ['nullable', $decimal],
            'lines.*.unit_extra_cost' => ['nullable', $decimal],
        ], [
            'due_date.after_or_equal' => 'Vade, belge tarihinden önce olamaz.',
            'lines.*.product_id.distinct' => 'Her ürünü belgeye bir kez ekleyin.',
            'lines.*.*.regex' => 'Tutarları en fazla altı ondalık basamakla girin.',
        ]);
        $lines = array_map(static fn (array $line): array => [
            'product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity'],
            'unit_price' => self::decimal($line['unit_price']),
            'unit_discount' => self::decimal($line['unit_discount'] ?? '0'),
            'unit_extra_cost' => self::decimal($line['unit_extra_cost'] ?? '0'),
        ], $data['lines']);
        $document = [
            'supplier_id' => (int) $data['supplier_id'], 'operation' => strtolower($data['operation']),
            'document_number' => $data['document_number'], 'document_date' => $data['document_date'], 'due_date' => $data['due_date'] ?? null,
        ];
        $purchase = $this->purchases->record($company, $warehouse, $document, $lines, $user);

        return redirect()->route('stock.purchases.show', [$company, $warehouse, $purchase])->with('status', 'Mal alımı stoka işlendi.');
    }

    public function show(Request $request, int $company, int $warehouse, int $purchase): View
    {
        $this->authorization->authorize($request->user(), $company, 'stock.view');
        $document = DB::table('stock_purchases as purchase')->join('suppliers as supplier', 'supplier.id', '=', 'purchase.supplier_id')
            ->where('purchase.company_id', $company)->where('purchase.warehouse_id', $warehouse)->where('purchase.id', $purchase)
            ->first(['purchase.*', 'supplier.name as supplier_name']);
        abort_if($document === null, 404);
        $lines = DB::table('stock_purchase_lines as line')->join('stock_movements as movement', 'movement.id', '=', 'line.movement_id')
            ->join('products as product', 'product.id', '=', 'movement.product_id')->where('line.purchase_id', $purchase)
            ->orderBy('movement.id')->get(['line.*', 'product.name', 'movement.quantity', 'movement.cost']);

        return view('management.stock.purchase', compact('company', 'warehouse', 'document', 'lines'));
    }

    private function warehouseName(int $company, int $warehouse): string
    {
        $name = DB::table('warehouses')->where('company_id', $company)->where('id', $warehouse)->value('name');
        abort_if($name === null, 404);

        return $name;
    }

    private static function decimal(string $value): string
    {
        return (string) BigDecimal::of(str_replace(',', '.', $value))->toScale(6);
    }
}
