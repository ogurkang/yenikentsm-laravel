<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\QuantityPricing;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class ProductPriceController extends Controller
{
    private const TYPES = ['general' => 'Genel', 'retail' => 'Perakende', 'wholesale' => 'Toptan'];

    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company, int $product): View
    {
        $this->authorization->authorize($request->user(), $company, 'products.view');
        $this->authorization->authorize($request->user(), $company, 'products.prices.view');
        $name = $this->product($company, $product)->value('name');
        abort_if($name === null, 404);

        $prices = $this->prices($company, $product);
        $current = [];
        foreach (self::TYPES as $type => $label) {
            $current[$type] = (clone $prices)->where('price_type', $type)->whereNull('customer_id')->whereNull('group_name')->orderByDesc('effective_at')->orderByDesc('id')->first();
        }
        $history = $prices->orderByDesc('id')->cursorPaginate(10);
        $bandsByPrice = DB::table('product_price_bands')
            ->whereIn('product_price_id', $history->getCollection()->pluck('id'))
            ->orderBy('starts_at')->get()->groupBy('product_price_id');

        return view('management.products.prices', compact('company', 'product', 'name', 'current', 'history', 'bandsByPrice') + ['types' => self::TYPES]);
    }

    public function store(Request $request, int $company, int $product): RedirectResponse
    {
        $actor = $request->user();
        foreach (['products.view', 'products.prices.view', 'products.prices.update'] as $permission) {
            $this->authorization->authorize($actor, $company, $permission);
        }

        DB::transaction(function () use ($request, $actor, $company, $product): void {
            abort_if($this->product($company, $product)->lockForUpdate()->value('id') === null, 404);

            $data = $request->validate([
                'price_type' => ['required', 'in:general,retail,wholesale,customer,group'],
                'amount' => ['required', 'regex:/^'.QuantityPricing::AMOUNT_PATTERN.'$/D'],
                'bands' => ['nullable', 'string', 'max:1000'],
                'customer_id' => ['exclude_unless:price_type,customer', 'required', 'integer', 'min:1', Rule::exists('customers', 'id')->where('company_id', $company)],
                'group_name' => ['exclude_unless:price_type,group', 'required', 'string', 'max:100', Rule::exists('customers', 'group_name')->where('company_id', $company)],
            ], [
                'price_type.required' => 'Fiyat türü zorunludur.',
                'price_type.in' => 'Geçerli bir fiyat türü seçin.',
                'customer_id.required' => 'Müşteri numarası zorunludur.',
                'customer_id.exists' => 'Bu firmaya ait bir müşteri numarası girin.',
                'group_name.required' => 'Grup adı zorunludur.',
                'group_name.exists' => 'Bu firmada kullanılan bir müşteri grubu girin.',
                'amount.required' => 'Fiyat zorunludur.',
                'amount.regex' => 'Fiyatı en fazla iki ondalık basamakla girin.',
            ]);

            $amount = QuantityPricing::amount((string) $data['amount']);
            $bands = QuantityPricing::bands($data['bands'] ?? null);
            $prices = $this->prices($company, $product);
            $customer = $data['customer_id'] ?? null;
            $group = $data['group_name'] ?? null;
            $type = $customer !== null || $group !== null ? 'general' : $data['price_type'];
            $previous = (clone $prices)->where('price_type', $type)->where('customer_id', $customer)->where('group_name', $group)
                ->orderByDesc('effective_at')->orderByDesc('id')->first(['id', 'amount', 'effective_at']);
            if ($previous !== null && QuantityPricing::amount((string) $previous->amount) === $amount
                && $this->bands($previous->id) === $bands) {
                return;
            }

            $priceId = $prices->insertGetId([
                'company_id' => $company,
                'product_id' => $product,
                'actor_id' => $actor->getKey(),
                'actor_name' => $actor->name,
                'price_type' => $type,
                'customer_id' => $customer,
                'group_name' => $group,
                'amount' => $amount,
                'effective_at' => max(now('UTC')->format('Y-m-d H:i:s.u'), $previous?->effective_at ?? ''),
            ]);
            if ($bands !== []) {
                $rows = [];
                foreach ($bands as $start => $unitAmount) {
                    $rows[] = ['product_price_id' => $priceId, 'starts_at' => $start, 'amount' => $unitAmount];
                }
                DB::table('product_price_bands')->insert($rows);
            }
        }, attempts: 3);

        return redirect()->route('products.prices.index', [$company, $product])->with('status', 'Fiyat kaydedildi.');
    }

    private function bands(int $price): array
    {
        return DB::table('product_price_bands')->where('product_price_id', $price)
            ->orderBy('starts_at')->pluck('amount', 'starts_at')
            ->map(fn ($amount): string => QuantityPricing::amount((string) $amount))->all();
    }

    private function product(int $company, int $product): Builder
    {
        return DB::table('products')->where('company_id', $company)->where('id', $product);
    }

    private function prices(int $company, int $product): Builder
    {
        return DB::table('product_prices')->where('company_id', $company)->where('product_id', $product);
    }
}
