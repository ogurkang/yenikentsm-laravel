<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class ProductController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'products.view');
        $products = DB::table('products')->where('products.company_id', $company)
            ->join('suppliers', 'products.supplier_id', '=', 'suppliers.id')
            ->orderByDesc('products.id')->cursorPaginate(10, ['products.*', 'suppliers.name as supplier_name']);

        return view('management.products.index', compact('company', 'products'));
    }

    public function form(Request $request, int $company, ?int $product = null): View
    {
        $entry = $this->editableRecord($request, $company, $product);
        $suppliers = DB::table('suppliers')->where('company_id', $company)
            ->where(fn (Builder $query) => $query->where('active', true)->orWhere('id', $entry?->supplier_id))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'active']);

        return view('management.products.form', compact('company', 'entry', 'suppliers'));
    }

    public function save(Request $request, int $company, ?int $product = null): RedirectResponse
    {
        $entry = $this->editableRecord($request, $company, $product);
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where(fn (Builder $query) => $query
                ->where('company_id', $company)
                ->where(fn (Builder $supplier) => $supplier->where('active', true)->orWhere('id', $entry?->supplier_id)))],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'subcategory' => ['nullable', 'string', 'max:100'],
            'packaging' => ['nullable', 'string', 'max:80'],
            'volume_liters' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,9999999.999'],
            'weight_kg' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,9999999.999'],
            'units_per_pack' => ['required', 'integer', 'between:1,1000000'],
            'vat_rate' => ['required', 'numeric', 'decimal:0,2', 'between:0,100'],
            'description' => ['nullable', 'string', 'max:4000'],
            'active' => ['required', 'boolean'],
            'store_visible' => ['required', 'boolean'],
        ], [
            'required' => ':attribute zorunludur.',
            'supplier_id.exists' => 'Bu firma için seçilebilir bir tedarikçi belirtin.',
            'numeric' => ':attribute sayı olmalıdır.',
            'decimal' => ':attribute için ondalık basamak sayısını kontrol edin.',
            'integer' => ':attribute tam sayı olmalıdır.',
            'between' => ':attribute :min ile :max arasında olmalıdır.',
            'max' => ':attribute en fazla :max karakter olabilir.',
        ], [
            'supplier_id' => 'Tedarikçi', 'name' => 'Ürün adı', 'brand' => 'Marka',
            'category' => 'Kategori', 'subcategory' => 'Alt kategori', 'packaging' => 'Ambalaj',
            'volume_liters' => 'Hacim', 'weight_kg' => 'Ağırlık', 'units_per_pack' => 'Paket içi adet', 'vat_rate' => 'KDV oranı',
            'description' => 'Açıklama', 'active' => 'Etkinlik durumu', 'store_visible' => 'Mağaza görünürlüğü',
        ]);

        $data['updated_at'] = now();
        if ($product === null) {
            DB::table('products')->insert($data + ['company_id' => $company, 'created_at' => now()]);
        } else {
            DB::transaction(function () use ($company, $product, $data): void {
                DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
                $query = DB::table('products')->where('company_id', $company)->where('id', $product);
                $oldRate = (clone $query)->lockForUpdate()->value('vat_rate');
                if ((float) $oldRate !== (float) $data['vat_rate']) {
                    DB::table('product_vat_changes')->insert(['product_id' => $product, 'previous_rate' => $oldRate,
                        'changed_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
                }
                $query->update($data);
            }, attempts: 3);
        }

        return redirect()->route('products.index', $company)->with('status', 'Ürün kaydedildi.');
    }

    private function editableRecord(Request $request, int $company, ?int $product): ?object
    {
        $this->authorization->authorize($request->user(), $company, $product === null ? 'products.create' : 'products.update');
        $entry = $product === null ? null : DB::table('products')->where('company_id', $company)->where('id', $product)->first();
        abort_if($product !== null && $entry === null, 404);

        return $entry;
    }
}
