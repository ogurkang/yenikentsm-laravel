<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\OrderDeliveries;
use App\Support\OrderProductReturnCredits;
use App\Support\Orders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class OrderController extends Controller
{
    private const SCHEDULE_RULES = [
        'preferred_date' => ['nullable', 'required_with:preferred_start,preferred_end', BusinessDate::STORAGE_RULE],
        'preferred_start' => ['nullable', 'required_with:preferred_end', 'date_format:H:i'],
        'preferred_end' => ['nullable', 'required_with:preferred_start', 'date_format:H:i', 'after:preferred_start'],
    ];

    private const SCHEDULE_MESSAGES = [
        'preferred_date.required_with' => 'Saat aralığı için teslimat tarihini girin.',
        'preferred_start.required_with' => 'Başlangıç saatini girin.',
        'preferred_end.required_with' => 'Bitiş saatini girin.',
        'preferred_start.date_format' => 'Başlangıç saatini SS:DD biçiminde girin.',
        'preferred_end.date_format' => 'Bitiş saatini SS:DD biçiminde girin.',
        'preferred_end.after' => 'Bitiş saati başlangıç saatinden sonra olmalıdır.',
    ];

    public function __construct(private readonly CompanyAuthorization $authorization, private readonly Orders $orders, private readonly OrderDeliveries $deliveries) {}

    public function pendingDemand(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $search = $data['q'] ?? '';
        $products = $this->deliveries->pendingDemand($company, $search)->simplePaginate(10)->withQueryString();

        return view('management.customers.pending-demand', compact('company', 'products', 'search'));
    }

    public function pendingOrders(Request $request, int $company, int $product): View
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        $name = DB::table('products')->where(['company_id' => $company, 'id' => $product])->value('name');
        abort_if($name === null, 404);
        $orders = $this->deliveries->pendingOrders($company, $product)->simplePaginate(10);

        return view('management.customers.pending-orders', compact('company', 'name', 'orders'));
    }

    public function index(Request $request, int $company, int $customer): View
    {
        $record = $this->customer($request, $company, $customer);
        $shortAtAcceptance = DB::table('order_lines')->whereColumn('order_id', 'orders.id')
            ->where('shortage_at_acceptance', '>', 0)->selectRaw('1')->limit(1);
        $orders = $this->orders->withBalance($company, $customer)->selectSub($shortAtAcceptance, 'had_shortage')
            ->orderByDesc('id')->cursorPaginate(10);
        $canCreate = $record->active && $this->authorization->allows($request->user(), $company, 'customers.orders.create');
        $products = $canCreate ? DB::table('products')->where(['company_id' => $company, 'active' => true])->orderBy('name')->get(['id', 'name']) : collect();
        $channels = Orders::CHANNELS;

        $addresses = $canCreate ? DB::table('customer_addresses')->where('customer_id', $customer)
            ->orderBy('label')->orderBy('id')->get(['id', 'label', 'district', 'street', 'building', 'unit']) : collect();

        return view('management.customers.orders', compact('company', 'customer', 'record', 'orders', 'canCreate', 'products', 'channels', 'addresses'));
    }

    public function show(Request $request, int $company, int $customer, int $order): View
    {
        $record = $this->customer($request, $company, $customer);
        $changes = DB::table('order_recipient_changes');
        $schedules = DB::table('order_schedule_changes');
        $addressHistory = DB::table('order_address_changes');
        $entry = $this->orders->withBalance($company, $customer)->where('orders.id', $order)
            ->selectSub((clone $schedules)->whereColumn('order_id', 'orders.id')->selectRaw('COALESCE(MAX(id), 0)'), 'schedule_revision')
            ->selectSub((clone $addressHistory)->whereColumn('order_id', 'orders.id')->selectRaw('COALESCE(MAX(id), 0)'), 'address_revision')
            ->selectSub((clone $changes)->whereColumn('order_id', 'orders.id')->selectRaw('COALESCE(MAX(id), 0)'), 'recipient_revision')->first();
        abort_if($entry === null, 404);
        $changesByLine = DB::table('order_quantity_changes')->whereColumn('order_line_id', 'order_lines.id')->selectRaw('COALESCE(MAX(id), 0)');
        $lines = $this->deliveries->lines($order)->selectSub($changesByLine, 'quantity_revision')->orderBy('id')->get();
        $quantityChanges = DB::table('order_quantity_changes')->where('order_id', $order)->orderByDesc('id')
            ->cursorPaginate(10, ['*'], 'quantity_cursor')->withQueryString();
        $cancellationChanges = DB::table('order_line_cancellations')->where('order_id', $order)->orderByDesc('id')
            ->cursorPaginate(10, ['*'], 'cancellation_cursor')->withQueryString();
        $addressChanges = $addressHistory->where('order_id', $order)->orderByDesc('id')->cursorPaginate(10, ['*'], 'address_cursor')->withQueryString();
        $scheduleChanges = $schedules->where('order_id', $order)->orderByDesc('id')->cursorPaginate(10, ['*'], 'schedule_cursor')->withQueryString();
        $recipientChanges = $changes->where('order_id', $order)->orderByDesc('id')->cursorPaginate(10, ['*'], 'recipient_cursor')->withQueryString();
        $canEditRecipient = $entry->status === 'accepted' && $lines->sum('delivered_quantity') == 0
            && $this->authorization->allowsManager($company, $request->user()->id);
        $canCancel = $canEditRecipient;
        $addressOptions = $canEditRecipient && $entry->delivery_type === 'address'
            ? DB::table('customer_addresses')->where('customer_id', $customer)->orderBy('label')->orderBy('id')->get() : collect();
        $deliveries = $this->deliveries->history($order)->orderByDesc('delivery_id')->cursorPaginate(10, ['*'], 'delivery_cursor')->withQueryString();
        $deliveryLines = DB::table('order_delivery_lines as line')->join('order_lines as ordered', 'ordered.id', '=', 'line.order_line_id')
            ->whereIn('line.order_delivery_id', $deliveries->pluck('id'))->orderBy('line.id')
            ->get(['line.order_delivery_id', 'line.quantity', 'ordered.product_name'])->groupBy('order_delivery_id');
        $deliveryOffsets = DB::table('order_product_return_offset_applications')->whereIn('order_delivery_id', $deliveries->pluck('id'))
            ->orderBy('id')->get()->groupBy('order_delivery_id');
        $canCollect = (int) $entry->delivered_cents > (int) $entry->applied_cents + (int) $entry->collected_cents + (int) $entry->returned_cents
            + (int) $entry->reserved_return_cents + (int) $entry->applied_product_offset_cents
            && $this->authorization->allows($request->user(), $company, 'customers.account.view')
            && $this->authorization->allows($request->user(), $company, 'customers.collections.create');

        $canDeliver = $entry->status === 'accepted' && $this->authorization->allows($request->user(), $company, 'customers.orders.deliver');
        $warehouses = $canDeliver ? DB::table('warehouses')->where('company_id', $company)->orderBy('name')->get(['id', 'name']) : collect();
        $offsets = DB::table('deposit_returns')->where(['order_id' => $order, 'decision' => 'approved'])
            ->where('order_offset_cents', '>', 0)->orderByDesc('id')->cursorPaginate(10)->withQueryString();
        $productOffsets = OrderProductReturnCredits::entries()->where('credit.offset_order_id', $order)
            ->select('credit.*', 'credit.id as credit_row_id', 'original_delivery.order_id as source_order_id')
            ->orderByDesc('credit_row_id')->cursorPaginate(10, ['*'], 'product_offset_cursor')->withQueryString();
        $channels = Orders::CHANNELS;

        $addableProducts = $canEditRecipient && $lines->count() < 5 ? DB::table('products')->where(['company_id' => $company, 'active' => true])
            ->whereNotIn('id', $lines->pluck('product_id'))->orderBy('name')->get(['id', 'name']) : collect();
        $additions = DB::table('order_line_additions as addition')->join('order_lines as line', 'line.id', '=', 'addition.order_line_id')
            ->where('addition.order_id', $order)->orderByDesc('addition.id')->get(['addition.*', 'line.product_name']);

        return view('management.customers.order', compact('company', 'customer', 'record', 'entry', 'lines', 'offsets', 'productOffsets', 'channels', 'deliveries', 'canDeliver', 'canCollect', 'warehouses', 'deliveryLines', 'deliveryOffsets', 'recipientChanges', 'canEditRecipient', 'canCancel', 'scheduleChanges', 'addressChanges', 'addressOptions', 'quantityChanges', 'cancellationChanges', 'addableProducts', 'additions'));
    }

    public function addLine(Request $request, int $company, int $customer, int $order): RedirectResponse
    {
        $this->customer($request, $company, $customer);
        $this->authorization->authorizeManager($company, $request->user()->id);
        $data = $request->validate(['operation' => ['required', 'uuid'], 'product_id' => ['required', 'integer', 'min:1'],
            'added_quantity' => ['required', 'integer', 'between:1,10000']]);
        $this->orders->addLine($company, $customer, $order, (int) $data['product_id'], (int) $data['added_quantity'], $data['operation'], $request->user());

        return redirect()->route('customers.orders.show', [$company, $customer, $order])->with('status', 'Ürün siparişe eklendi.');
    }

    public function updateQuantity(Request $request, int $company, int $customer, int $order, int $line): RedirectResponse
    {
        $this->customer($request, $company, $customer);
        $this->authorization->authorizeManager($company, $request->user()->id);
        $data = $request->validate(['quantity_revision' => ['required', 'integer', 'min:0'], 'quantity' => ['required', 'integer', 'between:1,10000']]);
        $this->orders->updateQuantity($company, $customer, $order, $line, (int) $data['quantity'], (int) $data['quantity_revision'], $request->user());

        return redirect()->route('customers.orders.show', [$company, $customer, $order])->with('status', 'Ürün miktarı kaydedildi.');
    }

    public function cancelQuantity(Request $request, int $company, int $customer, int $order, int $line): RedirectResponse
    {
        $this->customer($request, $company, $customer);
        $this->authorization->authorizeManager($company, $request->user()->id);
        $data = $request->validate([
            'operation' => ['required', 'uuid'], 'expected_quantity' => ['required', 'integer', 'min:0'],
            'quantity' => ['required', 'integer', 'between:1,10000'], 'reason' => ['required', 'string', 'max:500'],
        ]);
        $this->orders->cancelQuantity($company, $customer, $order, $line, (int) $data['quantity'],
            (int) $data['expected_quantity'], $data['operation'], $data['reason'], $request->user());

        return redirect()->route('customers.orders.show', [$company, $customer, $order])->with('status', 'SipariÅŸ miktarÄ± iptal edildi.');
    }

    public function updateAddress(Request $request, int $company, int $customer, int $order): RedirectResponse
    {
        $this->customer($request, $company, $customer);
        $this->authorization->authorizeManager($company, $request->user()->id);
        $data = $request->validate(['address_revision' => ['required', 'integer', 'min:0'], 'address_id' => ['required', 'integer', 'min:1']]);
        $this->orders->updateAddress($company, $customer, $order, (int) $data['address_id'], (int) $data['address_revision'], $request->user());

        return redirect()->route('customers.orders.show', [$company, $customer, $order])->with('status', 'Teslimat adresi kaydedildi.');
    }

    public function updateSchedule(Request $request, int $company, int $customer, int $order): RedirectResponse
    {
        $this->customer($request, $company, $customer);
        $this->authorization->authorizeManager($company, $request->user()->id);
        $rules = self::SCHEDULE_RULES;
        foreach ($rules as &$fieldRules) {
            $fieldRules[] = 'present';
        }
        $rules['schedule_revision'] = ['required', 'integer', 'min:0'];
        $data = BusinessDate::validate($request, $rules, self::SCHEDULE_MESSAGES);
        $this->orders->updateSchedule($company, $customer, $order, $data, $request->user());

        return redirect()->route('customers.orders.show', [$company, $customer, $order])->with('status', 'Teslimat zamanı kaydedildi.');
    }

    public function updateRecipient(Request $request, int $company, int $customer, int $order): RedirectResponse
    {
        $this->customer($request, $company, $customer);
        $this->authorization->authorizeManager($company, $request->user()->id);
        $data = $request->validate([
            'recipient_revision' => ['required', 'integer', 'min:0'],
            'recipient_name' => ['present', 'nullable', 'string', 'max:120'],
            'recipient_phone' => ['present', 'nullable', 'string', 'max:25', 'regex:/^(?=.*[0-9])[+0-9() .-]+$/'],
        ]);
        $this->orders->updateRecipient($company, $customer, $order, $data, $request->user());

        return redirect()->route('customers.orders.show', [$company, $customer, $order])->with('status', 'Alıcı bilgileri kaydedildi.');
    }

    public function store(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->customer($request, $company, $customer);
        $this->authorization->authorize($request->user(), $company, 'customers.orders.create');
        $data = BusinessDate::validate($request, [
            'operation' => ['required', 'uuid'],
            'channel' => ['required', 'in:'.implode(',', array_keys(Orders::CHANNELS))],
            'price_channel' => ['required', 'in:retail,wholesale'],
            'delivery_type' => ['sometimes', 'required', 'string', 'in:'.implode(',', array_keys(Orders::DELIVERY_TYPES))],
            'address_id' => ['exclude_unless:delivery_type,address', 'nullable', 'integer', 'min:1'],
            'recipient_name' => ['nullable', 'string', 'max:120'],
            'is_priority' => ['sometimes', 'boolean'],
            ...self::SCHEDULE_RULES,
            'recipient_phone' => ['nullable', 'string', 'max:25', 'regex:/^(?=.*[0-9])[+0-9() .-]+$/'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:5'],
            'lines.*' => ['required', 'array:product_id,quantity'],
            'lines.0.product_id' => ['required'],
            'lines.0.quantity' => ['required'],
            'lines.*.product_id' => ['nullable', 'required_with:lines.*.quantity', 'integer', 'min:1', 'distinct'],
            'lines.*.quantity' => ['nullable', 'required_with:lines.*.product_id', 'integer', 'between:1,10000'],
        ], [
            ...self::SCHEDULE_MESSAGES,
            'delivery_type.required' => 'Teslimat türünü seçin.',
            'is_priority.boolean' => 'Öncelikli sipariş alanı için geçerli bir seçim yapın.',
            'delivery_type.in' => 'Listeden geçerli bir teslimat türü seçin.',
        ]);
        $data['lines'] = array_values(array_map(static fn (array $line): array => [
            'product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity'],
        ], array_filter($data['lines'], static fn (array $line): bool => isset($line['product_id']))));
        $order = $this->orders->create($company, $customer, $data, $request->user());

        return redirect()->route('customers.orders.show', [$company, $customer, $order])->with('status', 'Sipariş kaydedildi.');
    }

    public function deliver(Request $request, int $company, int $customer, int $order): RedirectResponse
    {
        $this->customer($request, $company, $customer);
        $this->authorization->authorize($request->user(), $company, 'customers.orders.deliver');
        $data = $request->validate([
            'operation' => ['required', 'uuid'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
            'quantities' => ['required', 'array', 'max:5'],
            'quantities.*' => ['nullable', 'integer', 'between:0,10000'],
        ]);
        $quantities = [];
        foreach ($data['quantities'] as $line => $quantity) {
            if (! is_int($line) || $line < 1) {
                throw ValidationException::withMessages(['quantities' => 'Geçerli sipariş kalemlerini seçin.']);
            }
            if ((int) $quantity > 0) {
                $quantities[$line] = (int) $quantity;
            }
        }
        $this->deliveries->deliver($company, $customer, $order, [
            'operation' => $data['operation'], 'warehouse_id' => (int) $data['warehouse_id'],
            'note' => $data['note'] ?? null, 'quantities' => $quantities,
        ], $request->user());

        return redirect()->route('customers.orders.show', [$company, $customer, $order])->with('status', 'Teslimat kaydedildi.');
    }

    private function customer(Request $request, int $company, int $customer): object
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $this->authorization->authorize($request->user(), $company, 'customers.orders.view');
        $record = DB::table('customers')->where(['company_id' => $company, 'id' => $customer])->first(['name', 'active']);
        abort_if($record === null, 404);

        return $record;
    }
}
