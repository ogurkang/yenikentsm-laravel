<?php

namespace App\Support;

use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Orders
{
    public const OFFSET_STATUSES = ['accepted', 'delivered'];

    public const DELIVERY_TYPES = ['address' => 'Adrese teslim', 'warehouse_pickup' => 'Depodan alım', 'vehicle_sale' => 'Araçtan satış'];

    public const CHANNELS = ['phone' => 'Telefon', 'whatsapp' => 'WhatsApp', 'in_person' => 'Yüz yüze', 'field' => 'Saha', 'other' => 'Diğer'];

    public function __construct(private readonly ProductPricing $pricing, private readonly CollectionAllocations $allocations, private readonly StockLedger $stock) {}

    public function forCustomer(int $company, int $customer): Builder
    {
        return DB::table('orders')->where(['orders.company_id' => $company, 'orders.customer_id' => $customer]);
    }

    public function withBalance(int $company, int $customer): Builder
    {
        $offsets = DB::table('deposit_returns')->whereColumn('order_id', 'orders.id')->where('decision', 'approved')
            ->selectRaw('COALESCE(SUM(order_offset_cents), 0)');

        $sales = DB::table('order_deliveries')->whereColumn('order_id', 'orders.id')->selectRaw('COALESCE(SUM(gross_cents), 0)');
        $applied = DB::table('order_deposit_applications')->whereColumn('order_id', 'orders.id')->selectRaw('COALESCE(SUM(amount_cents), 0)');

        $collected = $this->allocations->payments()
            ->join('order_deliveries as delivery', 'delivery.id', '=', 'payment.order_delivery_id')
            ->whereColumn('delivery.order_id', 'orders.id')->selectRaw('COALESCE(SUM(payment.amount_cents), 0)');
        $returns = OrderProductReturnCredits::entries()->whereColumn('original_delivery.order_id', 'orders.id')
            ->selectRaw('COALESCE(SUM(credit.amount_cents - credit.payout_cents - credit.offset_cents), 0)');
        $reserved = OrderProductPosRefunds::pendingDebts()->whereColumn('pending_delivery.order_id', 'orders.id');
        $productOffsets = DB::table('order_product_return_credits')->whereColumn('offset_order_id', 'orders.id')
            ->selectRaw('COALESCE(SUM(offset_cents), 0)');
        $appliedProductOffsets = DB::table('order_product_return_offset_applications as application')
            ->join('order_deliveries as applied_delivery', 'applied_delivery.id', '=', 'application.order_delivery_id')
            ->whereColumn('applied_delivery.order_id', 'orders.id')->selectRaw('COALESCE(SUM(application.amount_cents), 0)');

        return $this->forCustomer($company, $customer)->select('orders.*')->selectSub($offsets, 'offset_cents')
            ->selectSub($sales, 'delivered_cents')->selectSub($applied, 'applied_cents')->selectSub($collected, 'collected_cents')
            ->selectSub($returns, 'returned_cents')->selectSub($reserved, 'reserved_return_cents')
            ->selectSub($productOffsets, 'product_offset_cents')->selectSub($appliedProductOffsets, 'applied_product_offset_cents');
    }

    public function updateRecipient(int $company, int $customer, int $order, array $data, User $actor): void
    {
        DB::transaction(function () use ($company, $customer, $order, $data, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $query = $this->forCustomer($company, $customer)->where('id', $order);
            $entry = (clone $query)->first();
            abort_if($entry === null, 404);
            if ($entry->status !== 'accepted' || DB::table('order_deliveries')->where('order_id', $order)->exists()) {
                throw ValidationException::withMessages(['recipient_edit' => 'Teslimata başlanmış veya sipariş kapanmış. Alıcı değişikliği için sipariş numarasını yöneticinize bildirin.']);
            }
            if ($entry->recipient_name === $data['recipient_name'] && $entry->recipient_phone === $data['recipient_phone']) {
                return;
            }
            $revision = DB::table('order_recipient_changes')->where('order_id', $order)->max('id');
            if ((int) $revision !== (int) $data['recipient_revision']) {
                throw ValidationException::withMessages(['recipient_edit' => 'Alıcı bilgileri başka bir işlemde güncellendi. Sayfayı yenileyip güncel bilgileri kontrol edin. Gerekirse yöneticinize bildirin.']);
            }
            $query->update(['recipient_name' => $data['recipient_name'], 'recipient_phone' => $data['recipient_phone']]);
            DB::table('order_recipient_changes')->insert([
                'order_id' => $order, 'previous_name' => $entry->recipient_name, 'previous_phone' => $entry->recipient_phone,
                'new_name' => $data['recipient_name'], 'new_phone' => $data['recipient_phone'],
                'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function updateSchedule(int $company, int $customer, int $order, array $data, User $actor): void
    {
        DB::transaction(function () use ($company, $customer, $order, $data, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $query = $this->forCustomer($company, $customer)->where('id', $order);
            $entry = (clone $query)->first();
            abort_if($entry === null, 404);
            if ($entry->status !== 'accepted' || DB::table('order_deliveries')->where('order_id', $order)->exists()) {
                throw ValidationException::withMessages(['schedule_edit' => 'Teslimata başlanmış veya sipariş kapanmış. Teslimat zamanı değişikliği için sipariş numarasını yöneticinize bildirin.']);
            }
            $previous = ['preferred_date' => $entry->preferred_date,
                'preferred_start' => $entry->preferred_start === null ? null : substr($entry->preferred_start, 0, 5),
                'preferred_end' => $entry->preferred_end === null ? null : substr($entry->preferred_end, 0, 5)];
            $new = array_intersect_key($data, $previous);
            if ($previous == $new) {
                return;
            }
            $revision = DB::table('order_schedule_changes')->where('order_id', $order)->max('id');
            if ((int) $revision !== (int) $data['schedule_revision']) {
                throw ValidationException::withMessages(['schedule_edit' => 'Teslimat zamanı başka bir işlemde güncellendi. Sayfayı yenileyip yeni tercihi kontrol edin. Gerekirse yöneticinize bildirin.']);
            }
            $query->update($new);
            DB::table('order_schedule_changes')->insert([
                'order_id' => $order, 'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'previous_date' => $previous['preferred_date'], 'previous_start' => $previous['preferred_start'], 'previous_end' => $previous['preferred_end'],
                'new_date' => $new['preferred_date'], 'new_start' => $new['preferred_start'], 'new_end' => $new['preferred_end'],
            ]);
        }, attempts: 3);
    }

    private function addressSnapshot(int $customer, ?int $id): object
    {
        $address = DB::table('customer_addresses')->where('customer_id', $customer)->where('id', $id)->lockForUpdate()
            ->first(['id', 'label', 'province', 'district', 'delivery_region', 'neighborhood', 'street', 'building', 'unit',
                'directions', 'delivery_note', 'latitude', 'longitude']);
        if ($address === null) {
            throw ValidationException::withMessages(['address_id' => 'Bu müşteriye ait bir teslimat adresi seçin. Kayıtlı adres yoksa müşteri kartından adres ekleyin.']);
        }

        return $address;
    }

    public function updateAddress(int $company, int $customer, int $order, int $address, int $expectedRevision, User $actor): void
    {
        DB::transaction(function () use ($company, $customer, $order, $address, $expectedRevision, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $query = $this->forCustomer($company, $customer)->where('id', $order);
            $entry = (clone $query)->first();
            abort_if($entry === null, 404);
            if ($entry->delivery_type !== 'address' || $entry->status !== 'accepted' || DB::table('order_deliveries')->where('order_id', $order)->exists()) {
                throw ValidationException::withMessages(['address_edit' => 'Adres yalnızca adrese teslim siparişlerinde, ilk teslimattan önce değiştirilebilir. Sipariş türünü ve teslimat geçmişini kontrol edin. Gerekirse yöneticinize bildirin.']);
            }
            $changes = DB::table('order_address_changes')->where('order_id', $order);
            $last = $changes->orderByDesc('id')->first();
            if ((int) ($last->id ?? 0) !== $expectedRevision) {
                if ($last && (int) $last->previous_revision === $expectedRevision && (int) $last->actor_id === (int) $actor->id
                    && (int) json_decode($last->new_address)->id === $address) {
                    return;
                }
                throw ValidationException::withMessages(['address_edit' => 'Sipariş adresi güncellendi. Sayfayı yenileyip güncel adresi kontrol edin. Gerekirse yöneticinize bildirin.']);
            }
            $snapshot = $this->addressSnapshot($customer, $address);
            if ($entry->delivery_address !== null && json_decode($entry->delivery_address) == $snapshot) {
                return;
            }
            $new = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $query->update(['delivery_address' => $new]);
            DB::table('order_address_changes')->insert(['order_id' => $order, 'previous_revision' => $expectedRevision,
                'previous_address' => $entry->delivery_address, 'new_address' => $new, 'actor_id' => $actor->id,
                'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        }, attempts: 3);
    }

    public function updateQuantity(int $company, int $customer, int $order, int $lineId, int $quantity, int $revision, User $actor): void
    {
        DB::transaction(function () use ($company, $customer, $order, $lineId, $quantity, $revision, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = $this->withBalance($company, $customer)->where('orders.id', $order)->first();
            abort_if($entry === null, 404);
            $query = DB::table('order_lines')->where(['order_id' => $order, 'id' => $lineId]);
            $line = (clone $query)->first();
            abort_if($line === null, 404);
            if ($entry->status !== 'accepted' || DB::table('order_deliveries')->where('order_id', $order)->exists()) {
                throw ValidationException::withMessages(['quantity_edit' => 'Miktar yalnızca ilk teslimattan önce değiştirilebilir. Siparişin teslimat geçmişini kontrol edip yöneticinize bildirin.']);
            }
            if ((int) $line->quantity === $quantity) {
                return;
            }
            $latest = DB::table('order_quantity_changes')->where('order_line_id', $lineId)->max('id');
            if ((int) $latest !== $revision) {
                throw ValidationException::withMessages(['quantity_edit' => 'Ürün miktarı başka bir işlemde güncellendi. Sayfayı yenileyip yeni miktarı kontrol edin. Gerekirse yöneticinize bildirin.']);
            }
            $amount = DB::table('product_prices')->where('id', $line->product_price_id)->value('amount');
            $bands = DB::table('product_price_bands')->where('product_price_id', $line->product_price_id)
                ->orderBy('starts_at')->pluck('amount', 'starts_at')->all();
            $net = BigDecimal::of(QuantityPricing::total($quantity, (string) $amount, $bands))->multipliedBy(100)->toInt();
            $gross = self::grossCents($net, (string) $line->vat_rate);
            $total = (int) $entry->total_cents - (int) $line->gross_cents + $gross;
            if ($total < (int) $entry->offset_cents + (int) $entry->product_offset_cents) {
                throw ValidationException::withMessages(['quantity_edit' => 'Yeni sipariş tutarı bağlı mahsuplardan düşük. Mahsup kayıtlarını inceleyip yöneticinize bildirin.']);
            }
            $query->update(['quantity' => $quantity, 'net_cents' => $net, 'gross_cents' => $gross]);
            DB::table('orders')->where('id', $order)->update(['total_cents' => $total]);
            DB::table('order_quantity_changes')->insert([
                'order_id' => $order, 'order_line_id' => $lineId, 'product_name' => $line->product_name,
                'previous_quantity' => $line->quantity, 'new_quantity' => $quantity,
                'previous_gross_cents' => $line->gross_cents, 'new_gross_cents' => $gross,
                'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function cancelQuantity(int $company, int $customer, int $order, int $lineId, int $quantity,
        int $expectedQuantity, string $operation, string $reason, User $actor): void
    {
        $operation = strtolower($operation);
        $hash = hash('sha256', json_encode([$order, $lineId, $quantity, $expectedQuantity, $reason, $actor->id], JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($company, $customer, $order, $lineId, $quantity, $expectedQuantity, $operation, $reason, $actor, $hash): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $previous = DB::table('order_line_cancellations')->where(['order_id' => $order, 'operation' => $operation])
                ->first(['request_hash']);
            if ($previous !== null) {
                if ($previous->request_hash !== $hash) {
                    throw ValidationException::withMessages(['operation' => 'Bu iptal formu farklÄ± bilgilerle kaydedilmiÅŸ. SayfayÄ± yenileyin.']);
                }

                return;
            }

            $entry = $this->forCustomer($company, $customer)->where('id', $order)->first();
            abort_if($entry === null, 404);
            $line = DB::table('order_lines')->where(['order_id' => $order, 'id' => $lineId])->first();
            abort_if($line === null, 404);
            $delivered = (int) DB::table('order_delivery_lines')->where('order_line_id', $lineId)->sum('quantity');
            if ($entry->status !== 'accepted' || $delivered > 0 || DB::table('order_deliveries')->where('order_id', $order)->exists()) {
                throw ValidationException::withMessages(['line_cancel' => 'SipariÅŸte teslimat baÅŸladÄ±ktan sonra miktar iptal edilemez.']);
            }
            if ((int) $line->quantity !== $expectedQuantity) {
                throw ValidationException::withMessages(['line_cancel' => 'SipariÅŸ miktarÄ± baÅŸka bir iÅŸlemde deÄŸiÅŸti. SayfayÄ± yenileyip gÃ¼ncel miktarÄ± kontrol edin.']);
            }
            if ($quantity < 1 || $quantity > (int) $line->quantity) {
                throw ValidationException::withMessages(['quantity' => 'Ä°ptal adedi bekleyen sipariÅŸ miktarÄ±nÄ± aÅŸamaz.']);
            }

            $newQuantity = (int) $line->quantity - $quantity;
            $amount = DB::table('product_prices')->where('id', $line->product_price_id)->value('amount');
            $bands = DB::table('product_price_bands')->where('product_price_id', $line->product_price_id)
                ->orderBy('starts_at')->pluck('amount', 'starts_at')->all();
            $newNet = BigDecimal::of(QuantityPricing::total($newQuantity, (string) $amount, $bands))->multipliedBy(100)->toInt();
            $newGross = self::grossCents($newNet, (string) $line->vat_rate);
            $total = (int) $entry->total_cents - (int) $line->gross_cents + $newGross;

            DB::table('order_lines')->where('id', $lineId)->update([
                'quantity' => $newQuantity, 'net_cents' => $newNet, 'gross_cents' => $newGross,
            ]);
            DB::table('orders')->where('id', $order)->update([
                'total_cents' => $total,
                'status' => $this->hasPendingQuantity($order) ? 'accepted' : 'cancelled',
            ]);
            DB::table('order_line_cancellations')->insert([
                'order_id' => $order, 'order_line_id' => $lineId, 'operation' => $operation, 'request_hash' => $hash,
                'product_name' => $line->product_name, 'previous_quantity' => $line->quantity,
                'cancelled_quantity' => $quantity, 'new_quantity' => $newQuantity,
                'previous_gross_cents' => $line->gross_cents, 'new_gross_cents' => $newGross,
                'reason' => $reason, 'actor_id' => $actor->id, 'actor_name' => $actor->name,
                'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    private function hasPendingQuantity(int $order): bool
    {
        return DB::table('order_lines')->where('order_id', $order)->where('quantity', '>', 0)->exists();
    }

    public function addLine(int $company, int $customer, int $order, int $productId, int $quantity, string $operation, User $actor): void
    {
        DB::transaction(function () use ($company, $customer, $order, $productId, $quantity, $operation, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $entry = $this->forCustomer($company, $customer)->where('id', $order)->first();
            abort_if($entry === null, 404);
            $previous = DB::table('order_line_additions as addition')->join('order_lines as line', 'line.id', '=', 'addition.order_line_id')
                ->where(['addition.order_id' => $order, 'addition.operation' => strtolower($operation)])
                ->first(['addition.actor_id', 'line.product_id', 'addition.quantity']);
            if ($previous !== null) {
                if ((int) $previous->actor_id !== (int) $actor->id || (int) $previous->product_id !== $productId || (int) $previous->quantity !== $quantity) {
                    throw ValidationException::withMessages(['line_edit' => 'Bu form başka bir işlemde kullanıldı. Sayfayı yenileyin. Gerekirse yöneticinize bildirin.']);
                }

                return;
            }
            $lines = DB::table('order_lines')->where('order_id', $order);
            if ($entry->status !== 'accepted' || DB::table('order_deliveries')->where('order_id', $order)->exists()) {
                throw ValidationException::withMessages(['line_edit' => 'Yeni ürün yalnızca ilk teslimattan önce eklenebilir. Teslimat geçmişini kontrol edip yöneticinize bildirin.']);
            }
            if ((clone $lines)->where('product_id', $productId)->exists() || $lines->count() >= 5) {
                throw ValidationException::withMessages(['line_edit' => 'Ürün siparişte zaten var veya beş kalem sınırına ulaşıldı. Mevcut kalemleri kontrol edin. Gerekirse yöneticinize bildirin.']);
            }
            $product = DB::table('products')->where(['company_id' => $company, 'id' => $productId, 'active' => true])->first();
            $at = new \DateTimeImmutable($entry->recorded_at, new \DateTimeZone('UTC'));
            if ($entry->pricing_context !== null) {
                $group = json_decode($entry->pricing_context, true, flags: JSON_THROW_ON_ERROR)['group'];
            } else {
                $customerRow = DB::table('customers')->where(['company_id' => $company, 'id' => $customer])->first(['group_name', 'updated_at']);
                $cutoff = $at->format('Y-m-d H:i:s');
                if (! $customerRow->updated_at || $customerRow->updated_at >= $cutoff || ! $product?->updated_at || $product->updated_at >= $cutoff) {
                    throw ValidationException::withMessages(['line_edit' => 'Eski siparişin müşteri grubu veya ürün KDV oranı doğrulanamadı. Ek ürün için ayrı sipariş oluşturun veya yöneticinize bildirin.']);
                }
                $group = $customerRow->group_name;
            }
            $price = $product ? $this->pricing->quote($company, $productId, $customer, $group, $entry->price_channel, $quantity, $at) : null;
            if ($price === null) {
                throw ValidationException::withMessages(['line_edit' => 'Sipariş tarihinde geçerli fiyatı bulunan etkin bir ürün seçin. Gerekirse yöneticinize bildirin.']);
            }
            $vat = DB::table('product_vat_changes')->where('product_id', $productId)->where('changed_at', '>', $entry->recorded_at)
                ->orderBy('changed_at')->orderBy('id')->value('previous_rate') ?? $product->vat_rate;
            $net = BigDecimal::of($price['subtotal'])->multipliedBy(100)->toInt();
            $gross = self::grossCents($net, (string) $vat);
            $line = DB::table('order_lines')->insertGetId(['order_id' => $order, 'product_id' => $productId, 'product_name' => $product->name,
                'quantity' => $quantity, 'product_price_id' => $price['price_id'], 'vat_rate' => $vat, 'net_cents' => $net, 'gross_cents' => $gross]);
            DB::table('orders')->where('id', $order)->increment('total_cents', $gross);
            DB::table('order_line_additions')->insert(['order_id' => $order, 'order_line_id' => $line, 'operation' => strtolower($operation),
                'quantity' => $quantity, 'gross_cents' => $gross, 'actor_id' => $actor->id, 'actor_name' => $actor->name,
                'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        }, attempts: 3);
    }

    public function ensureAccepted(int $company, int $customer, int $order): object
    {
        $entry = $this->withBalance($company, $customer)->where('orders.id', $order)->first();
        if ($entry === null || ! in_array($entry->status, self::OFFSET_STATUSES, true)) {
            throw ValidationException::withMessages(['order_id' => 'Bu müşteriye ait açık bir sipariş seçin.']);
        }

        return $entry;
    }

    public static function grossCents(int $net, string $vat): int
    {
        return BigDecimal::of($net)->multipliedBy(BigDecimal::of($vat)->multipliedBy('0.01')->plus(1))
            ->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    /** The caller holds the company lock and records the source event in the same transaction. */
    public function applyDeposit(int $company, int $customer, int $order, string $date, string $recordedAt,
        User $actor, ?int $delivery = null, ?int $return = null): void
    {
        $entry = $this->ensureAccepted($company, $customer, $order);
        $available = (int) $entry->delivered_cents - (int) $entry->collected_cents - (int) $entry->returned_cents
            - (int) $entry->reserved_return_cents - (int) $entry->applied_product_offset_cents;
        $amount = min($available, (int) $entry->offset_cents) - (int) $entry->applied_cents;
        if ($amount <= 0) {
            return;
        }

        DB::table('order_deposit_applications')->insert([
            'order_id' => $order, 'order_delivery_id' => $delivery, 'deposit_return_id' => $return,
            'amount_cents' => $amount, 'applied_on' => $date, 'recorded_at' => $recordedAt,
            'actor_id' => $actor->id, 'actor_name' => $actor->name,
        ]);
    }

    /** @param array{operation: string, channel: string, price_channel: string, delivery_type?: string, is_priority?: bool|int|string, address_id?: int|string|null, note?: ?string, recipient_name?: ?string, recipient_phone?: ?string, preferred_date?: ?string, preferred_start?: ?string, preferred_end?: ?string, price_overrides?: array<int|string, string>, lines: list<array{product_id: int, quantity: int}>} $data */
    public function create(int $company, int $customer, array $data, User $actor): int
    {
        $operation = strtolower($data['operation']);
        $payload = [$customer, $actor->id, $data['channel'], $data['price_channel'], $data['note'] ?? null, $data['lines']];
        if (isset($data['recipient_name']) || isset($data['recipient_phone'])) {
            $payload[] = [$data['recipient_name'] ?? null, $data['recipient_phone'] ?? null];
        }
        $preferences = [
            'preferred_date' => $data['preferred_date'] ?? null,
            'preferred_start' => $data['preferred_start'] ?? null,
            'preferred_end' => $data['preferred_end'] ?? null,
        ];
        if ($preferences['preferred_date'] !== null) {
            $payload[] = $preferences;
        }
        if (isset($data['delivery_type'])) {
            $payload['delivery_type'] = $data['delivery_type'];
        }
        if (isset($data['address_id'])) {
            $payload['address_id'] = (int) $data['address_id'];
        }
        $priority = (bool) ($data['is_priority'] ?? false);
        if ($priority) {
            $payload['is_priority'] = true;
        }
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($company, $customer, $data, $actor, $operation, $hash, $preferences, $priority): int {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $previous = DB::table('orders')->where(['company_id' => $company, 'operation_id' => $operation])->first();
            if ($previous !== null) {
                if ($previous->request_hash !== $hash) {
                    throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş. Yeni sipariş için sayfayı yenileyin.']);
                }

                return (int) $previous->id;
            }

            $record = DB::table('customers')->where(['company_id' => $company, 'id' => $customer, 'active' => true])->first(['group_name']);
            if ($record === null) {
                throw ValidationException::withMessages(['customer' => 'Sipariş için etkin bir müşteri gerekli.']);
            }
            $time = now('UTC');
            $address = null;
            if (($data['delivery_type'] ?? null) === 'address') {
                $address = $this->addressSnapshot($customer, $data['address_id'] ?? null);
            }
            $products = DB::table('products')->where(['company_id' => $company, 'active' => true])
                ->whereIn('id', array_column($data['lines'], 'product_id'))->get(['id', 'name', 'vat_rate'])->keyBy('id');
            $lines = [];
            $available = $this->stock->balances($company, null)->whereIn('product_id', $products->keys())
                ->pluck('available_quantity', 'product_id');
            $total = 0;
            foreach ($data['lines'] as $index => $line) {
                $product = $products->get($line['product_id']);
                $price = $product === null ? null : $this->pricing->quote($company, (int) $product->id, $customer,
                    $record->group_name, $data['price_channel'], $line['quantity'], $time);
                if ($price === null) {
                    throw ValidationException::withMessages(['lines.'.$index.'.product_id' => 'Etkin ve geçerli fiyatı bulunan bir ürün seçin.']);
                }
                if (isset($data['price_overrides'][$product->id])) {
                    $price['subtotal'] = BigDecimal::of((string) $data['price_overrides'][$product->id])->multipliedBy($line['quantity'])->toScale(2)->__toString();
                }
                $net = BigDecimal::of($price['subtotal'])->multipliedBy(100)->toInt();
                $gross = self::grossCents($net, (string) $product->vat_rate);
                $total += $gross;
                $lines[] = [
                    'shortage_at_acceptance' => max(0, $line['quantity'] - max(0, (int) $available->get($product->id, 0))),
                    'product_id' => $product->id, 'product_price_id' => $price['price_id'], 'product_name' => $product->name,
                    'quantity' => $line['quantity'], 'net_cents' => $net, 'vat_rate' => $product->vat_rate, 'gross_cents' => $gross,
                ];
            }

            $order = DB::table('orders')->insertGetId($preferences + [
                'pricing_context' => json_encode(['group' => $record->group_name], JSON_THROW_ON_ERROR),
                'delivery_type' => $data['delivery_type'] ?? null,
                'is_priority' => $priority,
                'delivery_address' => $address === null ? null : json_encode($address, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'company_id' => $company, 'customer_id' => $customer, 'operation_id' => $operation, 'request_hash' => $hash,
                'channel' => $data['channel'], 'price_channel' => $data['price_channel'], 'total_cents' => $total,
                'recipient_name' => $data['recipient_name'] ?? null, 'recipient_phone' => $data['recipient_phone'] ?? null,
                'note' => $data['note'] ?? null, 'actor_id' => $actor->id, 'actor_name' => $actor->name, 'recorded_at' => $time->format('Y-m-d H:i:s.u'),
            ]);
            DB::table('order_lines')->insert(array_map(static fn (array $line): array => $line + ['order_id' => $order], $lines));

            return $order;
        }, attempts: 3);
    }
}
