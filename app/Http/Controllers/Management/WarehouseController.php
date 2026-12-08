<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\StockLedger;
use App\Support\StockThresholds;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class WarehouseController extends Controller
{
    public function index(Request $request, int $company, CompanyAuthorization $authorization): View
    {
        $authorization->authorize($request->user(), $company, 'stock.view');
        $warehouses = DB::table('warehouses')->where('company_id', $company)->orderByDesc('id')->cursorPaginate(10);

        return view('management.stock.warehouses', compact('company', 'warehouses'));
    }

    public function store(Request $request, int $company, CompanyAuthorization $authorization): RedirectResponse
    {
        $authorization->authorize($request->user(), $company, 'stock.warehouses.create');
        DB::transaction(function () use ($request, $company): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $name = $request->validate([
                'name' => ['required', 'string', 'max:120', Rule::unique('warehouses', 'name')->where('company_id', $company)],
            ], ['name.required' => 'Depo adı zorunludur.', 'name.unique' => 'Bu depo adı zaten kullanılıyor.'])['name'];
            DB::table('warehouses')->insert(['company_id' => $company, 'name' => $name]);
        }, attempts: 3);

        return redirect()->route('stock.index', $company)->with('status', 'Depo eklendi.');
    }

    public function show(Request $request, int $company, int $warehouse, CompanyAuthorization $authorization, StockThresholds $thresholds): View
    {
        $authorization->authorize($request->user(), $company, 'stock.view');
        $name = $this->name($company, $warehouse);
        $movements = DB::table('stock_movements')
            ->join('products', 'products.id', '=', 'stock_movements.product_id')
            ->leftJoin('stock_counts', 'stock_counts.movement_id', '=', 'stock_movements.id')
            ->leftJoin('stock_purchase_lines', 'stock_purchase_lines.movement_id', '=', 'stock_movements.id')
            ->leftJoin('stock_supplier_returns', 'stock_supplier_returns.movement_id', '=', 'stock_movements.id')
            ->leftJoin('order_delivery_lines as delivered', 'delivered.stock_movement_id', '=', 'stock_movements.id')
            ->leftJoin('order_deliveries as delivery', 'delivery.id', '=', 'delivered.order_delivery_id')
            ->leftJoin('order_product_return_movements as return_movement', 'return_movement.stock_movement_id', '=', 'stock_movements.id')
            ->leftJoin('order_product_returns as product_return', 'product_return.id', '=', 'return_movement.order_product_return_id')
            ->where('stock_movements.company_id', $company)->where('stock_movements.warehouse_id', $warehouse)
            ->select('stock_movements.*', 'products.name as product_name', 'stock_counts.id as count_id', 'stock_purchase_lines.purchase_id',
                'stock_supplier_returns.id as supplier_return_id', 'stock_supplier_returns.purchase_id as return_purchase_id',
                'delivery.order_id as sales_order_id', 'delivery.id as delivery_id', 'delivery.actor_name as delivery_actor', 'delivery.note as delivery_note',
                'product_return.id as product_return_id', 'product_return.requester_name as return_requester', 'product_return.reviewer_name as return_reviewer',
                'product_return.decided_at as return_decided_at', 'return_movement.original_receipt_id as return_original_receipt_id')
            ->orderByDesc('stock_movements.id')->cursorPaginate(10);
        $operation = (string) Str::uuid();
        $shortageOperation = (string) Str::uuid();
        $criticalStockCount = $thresholds->alertCount($company, $warehouse);

        return view('management.stock.movements', compact('company', 'warehouse', 'name', 'movements', 'operation', 'shortageOperation', 'criticalStockCount'));
    }

    public function record(Request $request, int $company, int $warehouse, CompanyAuthorization $authorization, StockLedger $ledger): RedirectResponse
    {
        $authorization->authorize($request->user(), $company, 'stock.view');
        $direction = $request->validate(['direction' => ['required', 'in:in,out,transfer,damage,waste,opening']])['direction'];
        $authorization->authorize($request->user(), $company, match ($direction) {
            'in' => 'stock.receipts.create',
            'out' => 'stock.issues.create',
            'transfer' => 'stock.transfers.create',
            'damage', 'waste' => 'stock.losses.create',
            'opening' => 'stock.openings.create',
        });
        $this->name($company, $warehouse);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $company)],
            'quantity' => ['required', 'integer', 'between:1,1000000000'],
            'operation' => ['required', 'uuid'],
            'destination_id' => ['exclude_unless:direction,transfer', 'required', 'integer',
                Rule::exists('warehouses', 'id')->where('company_id', $company)->whereNot('id', $warehouse)],
            'unit_cost' => ['exclude_unless:direction,in,opening', 'required', 'regex:/^[0-9]{1,6}(?:[.,][0-9]{1,6})?$/D'],
            'loss_reason' => ['exclude_unless:direction,damage,waste', 'required', 'string', 'max:500'],
            'opening_note' => ['exclude_unless:direction,opening', 'nullable', 'string', 'max:500'],
        ], [
            'destination_id.required' => 'Hedef depo Sıra No zorunludur.',
            'destination_id.exists' => 'Bu firmaya ait farklı bir hedef depo Sıra No girin.',
            'product_id.exists' => 'Bu firmaya ait bir ürün Sıra No girin.',
            'unit_cost.required' => 'Birim maliyet zorunludur.',
            'unit_cost.regex' => 'Birim maliyeti en fazla altı ondalık basamakla girin.',
            'loss_reason.required' => 'Hasar veya fire çıkışı için gerekçe yazın.',
        ]);

        try {
            if ($direction === 'transfer') {
                $ledger->transfer($company, $warehouse, (int) $data['destination_id'], (int) $data['product_id'],
                    $data['operation'], (int) $data['quantity'], (int) $request->user()->getKey());
            } elseif ($direction === 'damage' || $direction === 'waste') {
                $ledger->recordLoss($company, $warehouse, (int) $data['product_id'], $data['operation'],
                    (int) $data['quantity'], $direction, $data['loss_reason'], $request->user());
            } elseif ($direction === 'opening') {
                $ledger->recordOpening($company, $warehouse, (int) $data['product_id'], $data['operation'], (int) $data['quantity'],
                    str_replace(',', '.', $data['unit_cost']), $data['opening_note'] ?? null, $request->user());
            } else {
                $ledger->record($company, $warehouse, (int) $data['product_id'], $data['operation'], (int) $data['quantity'],
                    isset($data['unit_cost']) ? str_replace(',', '.', $data['unit_cost']) : null);
            }
        } catch (DomainException $exception) {
            $message = match ($exception->getMessage()) {
                'Insufficient stock for FIFO allocation.' => match ($direction) {
                    'out' => 'Bu depoda ürünün yeterli stoku yok. Fiziksel çıkış gerçekleştiyse gerekçeli eksi stok talebi gönderebilirsiniz.',
                    'transfer' => 'Transfer için kaynak depoda yeterli stok yok.',
                    default => 'Hasar veya fire çıkışı için yeterli stok yok. Depodaki adedi kontrol edin.',
                },
                'Stock operation was already used with different details.' => 'Bu işlem daha önce farklı bilgilerle kaydedildi. Sayfayı yenileyip tekrar deneyin.',
                'Opening stock requires a new warehouse product ledger.' => 'Bu ürün için depoda stok geçmişi var. Düzeltme gerekiyorsa depo sayımı kaydedip farkı yönetici onayına gönderin.',
                default => 'Depo veya ürün artık seçilemiyor.',
            };
            throw ValidationException::withMessages(['quantity' => $message]);
        }

        return redirect()->route('stock.show', [$company, $warehouse])
            ->with('status', match ($direction) {
                'transfer' => 'Depolar arası transfer kaydedildi.',
                'opening' => 'Açılış stoku kaydedildi.',
                default => 'Stok hareketi kaydedildi.',
            });
    }

    private function name(int $company, int $warehouse): string
    {
        $name = DB::table('warehouses')->where('company_id', $company)->where('id', $warehouse)->value('name');
        abort_if($name === null, 404);

        return $name;
    }
}
