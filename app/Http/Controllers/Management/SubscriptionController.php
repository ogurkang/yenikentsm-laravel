<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class SubscriptionController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company, int $customer): View
    {
        $this->customer($request, $company, $customer, 'customers.orders.view');
        $subscriptions = DB::table('subscriptions')->where(['company_id' => $company, 'customer_id' => $customer])
            ->orderByDesc('id')->simplePaginate(10);

        return view('management.customers.subscriptions', compact('company', 'customer', 'subscriptions'));
    }

    public function form(Request $request, int $company, int $customer, ?int $subscription = null): View
    {
        $this->customer($request, $company, $customer, 'customers.orders.create');
        $entry = $subscription === null ? null : DB::table('subscriptions')->where(['company_id' => $company, 'customer_id' => $customer, 'id' => $subscription])->first();
        abort_if($subscription !== null && $entry === null, 404);
        $products = DB::table('products')->where(['company_id' => $company, 'active' => true])->orderBy('name')->get(['id', 'name']);
        $itemRows = $entry === null ? collect() : DB::table('subscription_items')->where('subscription_id', $entry->id)->get(['product_id', 'quantity', 'fixed_unit_price']);
        $items = $itemRows->pluck('quantity', 'product_id');
        $fixedPrices = $itemRows->pluck('fixed_unit_price', 'product_id');
        $addresses = DB::table('customer_addresses')->where('customer_id', $customer)->orderBy('label')->get(['id', 'label', 'district', 'street', 'building', 'unit']);

        return view('management.customers.subscription-form', compact('company', 'customer', 'entry', 'products', 'items', 'fixedPrices', 'addresses'));
    }

    public function save(Request $request, int $company, int $customer, ?int $subscription = null): RedirectResponse
    {
        $this->customer($request, $company, $customer, 'customers.orders.create');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'frequency' => ['required', 'in:daily,weekly,biweekly,monthly,weekdays,custom'],
            'weekdays' => ['nullable', 'array'], 'weekdays.*' => ['integer', 'between:1,7'], 'interval_days' => ['nullable', 'integer', 'between:1,365'],
            'start_date' => ['required', BusinessDate::STORAGE_RULE], 'end_date' => ['nullable', BusinessDate::STORAGE_RULE, 'after_or_equal:start_date'],
            'next_order_date' => ['required', BusinessDate::STORAGE_RULE, 'after_or_equal:start_date'], 'pricing_mode' => ['required', 'in:current,fixed'],
            'channel' => ['required', 'in:phone,whatsapp,in_person,field,other'], 'price_channel' => ['required', 'in:retail,wholesale'],
            'delivery_type' => ['nullable', 'in:address,warehouse_pickup,vehicle_sale'], 'address_id' => ['nullable', 'integer'],
            'preferred_start' => ['nullable', 'date_format:H:i'], 'preferred_end' => ['nullable', 'date_format:H:i', 'after:preferred_start'], 'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'max:5'], 'items.*' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'fixed_prices' => ['nullable', 'array'], 'fixed_prices.*' => ['nullable', 'numeric', 'min:0.01', 'max:99999999.99'],
        ], [
            'next_order_date.after_or_equal' => 'İlk sipariş tarihi başlangıç tarihinden önce olamaz.',
            'preferred_end.after' => 'Bitiş saati başlangıç saatinden sonra olmalıdır.',
        ]);
        if ($data['frequency'] === 'weekdays' && empty($data['weekdays'])) {
            throw ValidationException::withMessages(['weekdays' => 'Hafta günlerini seçin.']);
        }
        if ($data['frequency'] === 'custom' && empty($data['interval_days'])) {
            throw ValidationException::withMessages(['interval_days' => 'Özel aralık için gün sayısını girin.']);
        }
        if (($data['delivery_type'] ?? null) === 'address') {
            $validAddress = DB::table('customer_addresses')->where(['id' => $data['address_id'] ?? 0, 'customer_id' => $customer])->exists();
            if (! $validAddress) {
                throw ValidationException::withMessages(['address_id' => 'Bu müşteriye ait bir teslimat adresi seçin.']);
            }
        }
        $data['items'] = array_filter($data['items'], static fn (mixed $quantity): bool => $quantity !== null && $quantity !== '');
        if ($data['items'] === []) {
            throw ValidationException::withMessages(['items' => 'En az bir ürün ve miktar seçin.']);
        }
        $data['fixed_prices'] = $data['fixed_prices'] ?? [];
        if ($data['pricing_mode'] === 'fixed') {
            foreach ($data['items'] as $productId => $quantity) {
                if (! isset($data['fixed_prices'][$productId]) || $data['fixed_prices'][$productId] === '') {
                    throw ValidationException::withMessages(['fixed_prices.'.$productId => 'Sabit fiyat seçildiğinde her ürün için birim fiyat girin.']);
                }
            }
        }
        $products = DB::table('products')->where(['company_id' => $company, 'active' => true])->whereIn('id', array_keys($data['items']))->pluck('id')->all();
        if (count($products) !== count($data['items'])) {
            throw ValidationException::withMessages(['items' => 'Yalnızca bu firmaya ait etkin ürünler seçilebilir.']);
        }
        $payload = collect($data)->except(['items', 'fixed_prices'])->all() + ['company_id' => $company, 'customer_id' => $customer, 'actor_id' => $request->user()->id, 'actor_name' => $request->user()->name];
        DB::transaction(function () use ($subscription, $company, $customer, $payload, $data): void {
            if ($subscription === null) {
                $subscription = DB::table('subscriptions')->insertGetId($payload + ['created_at' => now(), 'updated_at' => now()]);
            } else {
                abort_if(DB::table('subscriptions')->where(['company_id' => $company, 'customer_id' => $customer, 'id' => $subscription])->update($payload + ['updated_at' => now()]) === 0, 404);
                DB::table('subscription_items')->where('subscription_id', $subscription)->delete();
            }
            DB::table('subscription_items')->insert(array_map(function (int $productId, mixed $quantity) use ($data, $subscription): array {
                return ['subscription_id' => $subscription, 'product_id' => $productId, 'quantity' => (int) $quantity, 'fixed_unit_price' => $data['pricing_mode'] === 'fixed' ? $data['fixed_prices'][$productId] : null, 'created_at' => now(), 'updated_at' => now()];
            }, array_keys($data['items']), array_values($data['items'])));
        });

        return redirect()->route('customers.subscriptions.index', [$company, $customer])->with('status', 'Abonelik kaydedildi.');
    }

    public function cancel(Request $request, int $company, int $customer, int $subscription): RedirectResponse
    {
        $this->customer($request, $company, $customer, 'customers.orders.create');
        abort_if(DB::table('subscriptions')->where(['company_id' => $company, 'customer_id' => $customer, 'id' => $subscription])->update(['status' => 'cancelled', 'updated_at' => now()]) === 0, 404);

        return redirect()->route('customers.subscriptions.index', [$company, $customer])->with('status', 'Abonelik sonlandırıldı.');
    }

    private function customer(Request $request, int $company, int $customer, string $permission): object
    {
        $this->authorization->authorize($request->user(), $company, $permission);
        $record = DB::table('customers')->where(['company_id' => $company, 'id' => $customer])->first();
        abort_if($record === null, 404);

        return $record;
    }
}
