<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\StockThresholds;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class StockThresholdController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly StockThresholds $thresholds) {}

    public function index(Request $request, int $company, ?int $warehouse = null): View
    {
        $user = $request->user();
        $this->authorization->authorize($user, $company, 'stock.view');
        $name = $this->scopeName($company, $warehouse);
        $canUpdate = $this->authorization->allows($user, $company, 'stock.thresholds.update');
        $criticalOnly = $request->boolean('kritik');
        $thresholds = DB::query()->fromSub($this->thresholds->configured($company, $warehouse), 'thresholds')
            ->when($criticalOnly, fn ($query) => $query->where('is_critical', 1))
            ->orderBy('id')->cursorPaginate(10)->withQueryString();
        $parameters = $warehouse === null ? [$company] : [$company, $warehouse];
        $product = $request->integer('gecmis');
        $history = $product > 0 ? DB::table('stock_threshold_history')
            ->where(['company_id' => $company, 'warehouse_id' => $warehouse, 'product_id' => $product])
            ->orderByDesc('id')->cursorPaginate(10, ['*'], 'history_cursor')->withQueryString() : null;

        return view('management.stock.thresholds', compact('warehouse', 'name', 'canUpdate', 'criticalOnly', 'thresholds', 'parameters', 'product', 'history'));
    }

    public function update(Request $request, int $company, ?int $warehouse = null): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'stock.view');
        $this->authorization->authorize($request->user(), $company, 'stock.thresholds.update');
        $this->scopeName($company, $warehouse);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $company)],
            'threshold' => ['present', 'nullable', 'integer', 'between:0,1000000000'],
        ], ['product_id.exists' => 'Bu firmaya ait bir ürün Sıra No girin.']);
        $threshold = $data['threshold'] === null ? null : (int) $data['threshold'];
        $this->thresholds->update($company, $warehouse, (int) $data['product_id'], $threshold, $request->user());
        $parameters = ['company' => $company, 'gecmis' => $data['product_id']];
        if ($warehouse !== null) {
            $parameters['warehouse'] = $warehouse;
        }

        return redirect()->route($warehouse === null ? 'stock.thresholds.company' : 'stock.thresholds.warehouse', $parameters)
            ->with('status', $threshold === null ? 'Kritik stok eşiği kaldırıldı.' : 'Kritik stok eşiği kaydedildi.');
    }

    private function scopeName(int $company, ?int $warehouse): string
    {
        if ($warehouse === null) {
            return 'İşletme geneli';
        }
        $name = DB::table('warehouses')->where('company_id', $company)->where('id', $warehouse)->value('name');
        abort_if($name === null, 404);

        return $name;
    }
}
