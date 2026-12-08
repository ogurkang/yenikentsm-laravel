@extends('management.layout')
@section('title', 'Sipariş ayrıntısı')
@section('content')
    @php($money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)).' TL')
    <a href="{{ route('customers.orders.index', [$company, $customer]) }}">Siparişlere dön</a>
    <h1 class="h3 my-3">{{ $record->name }} · Sipariş {{ $entry->id }}</h1>
    @if (session('status'))<p class="alert alert-success" role="status">{{ session('status') }}</p>@endif
    @php($shortLines = $lines->where('shortage_at_acceptance', '>', 0))
    @if ($shortLines->isNotEmpty())
        <div class="alert alert-warning" role="status">
            <strong>Sipariş kabul edildiğinde stok yetersizdi.</strong>
            <ul class="mb-0">
                @foreach ($shortLines as $line)
                    <li>{{ $line->product_name }} · {{ $line->shortage_at_acceptance }} adet eksik</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    <p>{{ $channels[$entry->channel] }} · {{ $entry->price_channel === 'retail' ? 'Perakende' : 'Toptan' }} · {{ match (true) { $entry->status === 'cancelled' => 'İptal edildi', $entry->status === 'delivered' => 'Teslim edildi', $lines->sum('delivered_quantity') > 0 => 'Kısmi teslim edildi', default => 'Kabul edildi' } }}</p>
    @if ($errors->hasAny(['recipient_edit', 'schedule_edit', 'address_edit', 'quantity_edit', 'line_edit', 'line_cancel']))
        <dialog id="recipient-conflict" aria-label="Sipariş değişikliği kaydedilemedi">
            <p>{{ $errors->first('line_cancel') ?: ($errors->first('line_edit') ?: ($errors->first('recipient_edit') ?: ($errors->first('schedule_edit') ?: ($errors->first('address_edit') ?: $errors->first('quantity_edit'))))) }}</p><form method="dialog"><button class="btn btn-primary">Kapat</button></form>
        </dialog>
        <script>document.getElementById('recipient-conflict').showModal();</script>
    @endif
    <details class="mb-3" @if (request()->hasAny(['recipient_cursor', 'schedule_cursor', 'address_cursor', 'quantity_cursor', 'cancellation_cursor'])) open @endif>
        <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
        <div>{{ $entry->actor_name }} · {{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
        @if ($entry->note)<div>{{ $entry->note }}</div>@endif
        @if ($entry->is_priority)<div>Öncelikli olarak kaydedildi.</div>@endif
        @foreach ($recipientChanges as $change)
            <div class="border-top mt-2 pt-2">
                <strong>Alıcı değişikliği</strong> · {{ $change->actor_name }} · {{ \Illuminate\Support\Carbon::parse($change->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}
                <div>Önceki: {{ $change->previous_name ?? '—' }} · {{ $change->previous_phone ?? '—' }}</div>
                <div>Yeni: {{ $change->new_name ?? '—' }} · {{ $change->new_phone ?? '—' }}</div>
            </div>
        @endforeach
        @if ($recipientChanges->previousPageUrl())<a href="{{ $recipientChanges->previousPageUrl() }}">Önceki değişiklik sayfası</a>@endif
        @if ($recipientChanges->nextPageUrl())<a href="{{ $recipientChanges->nextPageUrl() }}">Sonraki değişiklik sayfası</a>@endif
        @foreach ($scheduleChanges as $change)
            <div class="border-top mt-2 pt-2">
                <strong>Teslimat zamanı değişikliği</strong> · {{ $change->actor_name }} · {{ \Illuminate\Support\Carbon::parse($change->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}
                @foreach (['previous' => 'Önceki', 'new' => 'Yeni'] as $key => $label)
                    <div>{{ $label }}: {{ $change->{$key.'_date'} ? \Illuminate\Support\Carbon::parse($change->{$key.'_date'})->format('d/m/Y') : 'Belirtilmemiş' }}
                        @if ($change->{$key.'_start'} !== null) · {{ substr($change->{$key.'_start'}, 0, 5) }} – {{ substr($change->{$key.'_end'}, 0, 5) }} @endif
                    </div>
                @endforeach
            </div>
        @endforeach
        @if ($scheduleChanges->previousPageUrl())<a href="{{ $scheduleChanges->previousPageUrl() }}">Önceki teslimat zamanı değişiklikleri</a>@endif
        @if ($scheduleChanges->nextPageUrl())<a href="{{ $scheduleChanges->nextPageUrl() }}">Sonraki teslimat zamanı değişiklikleri</a>@endif
        @foreach ($addressChanges as $change)
            <div class="border-top mt-2 pt-2">
                <strong>Teslimat adresi değişikliği</strong> · {{ $change->actor_name }} · {{ \Illuminate\Support\Carbon::parse($change->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}
                @foreach (['previous_address' => 'Önceki adres', 'new_address' => 'Yeni adres'] as $field => $label)
                    <div>{{ $label }}:
                        @if ($change->$field !== null)
                            @include('management.customers.address-snapshot', ['address' => json_decode($change->$field)])
                        @else
                            Belirtilmemiş
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
        @if ($addressChanges->previousPageUrl())<a href="{{ $addressChanges->previousPageUrl() }}">Önceki adres değişiklikleri</a>@endif
        @if ($addressChanges->nextPageUrl())<a href="{{ $addressChanges->nextPageUrl() }}">Sonraki adres değişiklikleri</a>@endif
        @foreach ($additions as $addition)
            <div class="border-top mt-2 pt-2"><strong>Ürün eklendi · {{ $addition->product_name }}</strong> · {{ $addition->quantity }} adet · {{ $money($addition->gross_cents) }} · {{ $addition->actor_name }} · {{ \Illuminate\Support\Carbon::parse($addition->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
        @endforeach
        @foreach ($quantityChanges as $change)
            <div class="border-top mt-2 pt-2">
                <strong>{{ $change->product_name }} · Miktar değişikliği</strong> · {{ $change->actor_name }} · {{ \Illuminate\Support\Carbon::parse($change->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}
                <div>Önceki: {{ $change->previous_quantity }} adet · {{ $money($change->previous_gross_cents) }}</div>
                <div>Yeni: {{ $change->new_quantity }} adet · {{ $money($change->new_gross_cents) }}</div>
            </div>
        @endforeach
        @if ($quantityChanges->previousPageUrl())<a href="{{ $quantityChanges->previousPageUrl() }}">Önceki miktar değişiklikleri</a>@endif
        @if ($quantityChanges->nextPageUrl())<a href="{{ $quantityChanges->nextPageUrl() }}">Sonraki miktar değişiklikleri</a>@endif
        @foreach ($cancellationChanges as $change)
            <div class="border-top mt-2 pt-2">
                <strong>{{ $change->product_name }} · Miktar iptali</strong> · {{ $change->actor_name }} · {{ \Illuminate\Support\Carbon::parse($change->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}
                <div>{{ $change->cancelled_quantity }} adet iptal edildi · Gerekçe: {{ $change->reason }}</div>
            </div>
        @endforeach
        @if ($cancellationChanges->previousPageUrl())<a href="{{ $cancellationChanges->previousPageUrl() }}">Önceki iptal kayıtları</a>@endif
        @if ($cancellationChanges->nextPageUrl())<a href="{{ $cancellationChanges->nextPageUrl() }}">Sonraki iptal kayıtları</a>@endif
    </details>
    @if ($canEditRecipient)
        @if ($addableProducts->isNotEmpty())
            <details class="mb-3" @if ($errors->hasAny(['added_quantity','product_id','line_edit'])) open @endif>
                <summary>Siparişe ürün ekle</summary>
                <form method="post" action="{{ route('customers.orders.lines.store', [$company, $customer, $entry->id]) }}">
                    @csrf
                    <input type="hidden" name="operation" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <label>Ürün <select class="form-select" name="product_id" required>
                        <option value="">Ürün seçin</option>
                        @foreach ($addableProducts as $product)
                            <option value="{{ $product->id }}" @selected(old('product_id') == $product->id)>{{ $product->name }}</option>
                        @endforeach
                    </select></label>
                    <label>Adet <input class="form-control" type="number" name="added_quantity" min="1" max="10000" value="{{ old('added_quantity', 1) }}" required></label>
                    <button class="btn btn-primary">Ürünü ekle</button>
                </form>
            </details>
        @endif
        <details class="mb-3" @if ($errors->has('quantity')) open @endif>
            <summary>Ürün miktarını düzenle</summary>
            @foreach ($lines as $line)
                @if ($canCancel && $line->quantity > 0)
                    <form method="post" class="my-2" action="{{ route('customers.orders.quantity.cancel', [$company, $customer, $entry->id, $line->id]) }}">
                        @csrf
                        <input type="hidden" name="operation" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="expected_quantity" value="{{ $line->quantity }}">
                        <label>{{ $line->product_name }} için iptal adedi
                            <input class="form-control" type="number" name="quantity" min="1" max="{{ $line->quantity }}" required>
                        </label>
                        <label>İptal gerekçesi
                            <input class="form-control" name="reason" maxlength="500" required>
                        </label>
                        <button class="btn btn-outline-danger">Miktarı iptal et</button>
                    </form>
                @endif
                <form method="post" class="my-2" action="{{ route('customers.orders.quantity.update', [$company, $customer, $entry->id, $line->id]) }}">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="quantity_revision" value="{{ $line->quantity_revision }}">
                    <label>{{ $line->product_name }} (adet)
                        <input class="form-control" type="number" name="quantity" min="1" max="10000" required value="{{ $line->quantity }}">
                    </label>
                    <button class="btn btn-primary">Miktarı kaydet</button>
                </form>
            @endforeach
        </details>
        @if ($entry->delivery_type === 'address')
            <details class="mb-3" @if ($errors->has('address_id')) open @endif>
                <summary>Teslimat adresini düzenle</summary>
                @if ($addressOptions->isEmpty())
                    <a href="{{ route('customers.addresses.index', [$company, $customer]) }}">Müşteri adreslerine git</a>
                @else
                    <form method="post" action="{{ route('customers.orders.address.update', [$company, $customer, $entry->id]) }}">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="address_revision" value="{{ old('address_revision', $entry->address_revision) }}">
                        <label class="form-label">Kayıtlı müşteri adresi
                            <select class="form-select" name="address_id" required>
                                <option value="">Adres seçin</option>
                                @foreach ($addressOptions as $option)
                                    <option value="{{ $option->id }}" @selected(old('address_id') == $option->id)>{{ $option->label }} · {{ $option->district }} {{ $option->street }} @if ($option->building !== null) No: {{ $option->building }} @endif @if ($option->unit !== null) Daire: {{ $option->unit }} @endif</option>
                                @endforeach
                            </select>
                        </label>
                        <button class="btn btn-primary">Teslimat adresini kaydet</button>
                    </form>
                @endif
            </details>
        @endif
        <details class="mb-3" @if ($errors->hasAny(['preferred_date', 'preferred_start', 'preferred_end'])) open @endif>
            <summary>Teslimat zamanını düzenle</summary>
            <form method="post" action="{{ route('customers.orders.schedule.update', [$company, $customer, $entry->id]) }}">
                @csrf
                @method('PATCH')
                <input type="hidden" name="schedule_revision" value="{{ old('schedule_revision', $entry->schedule_revision) }}">
                <label class="form-label">Tercih edilen tarih
                    <input name="preferred_date" class="form-control" placeholder="GG/AA/YYYY" maxlength="10" value="{{ old('preferred_date', $entry->preferred_date ? \Illuminate\Support\Carbon::parse($entry->preferred_date)->format('d/m/Y') : '') }}">
                </label>
                <label class="form-label">Başlangıç saati
                    <input type="time" class="form-control" name="preferred_start" value="{{ old('preferred_start', substr($entry->preferred_start ?? '', 0, 5)) }}">
                </label>
                <label class="form-label">Bitiş saati
                    <input type="time" class="form-control" name="preferred_end" value="{{ old('preferred_end', substr($entry->preferred_end ?? '', 0, 5)) }}">
                </label>
                <button class="btn btn-primary">Teslimat zamanını kaydet</button>
            </form>
        </details>
        <details class="mb-3" @if ($errors->hasAny(['recipient_name', 'recipient_phone'])) open @endif>
            <summary>Alternatif alıcıyı düzenle</summary>
            <form method="post" action="{{ route('customers.orders.recipient.update', [$company, $customer, $entry->id]) }}">
                @csrf
                @method('PATCH')
                <input type="hidden" name="recipient_revision" value="{{ old('recipient_revision', $entry->recipient_revision) }}">
                <label class="form-label">Alternatif teslim alacak kişi
                    <input class="form-control" name="recipient_name" maxlength="120" value="{{ old('recipient_name', $entry->recipient_name) }}">
                </label>
                <label class="form-label">Alternatif telefon
                    <input class="form-control" type="tel" name="recipient_phone" maxlength="25" value="{{ old('recipient_phone', $entry->recipient_phone) }}">
                </label>
                <button class="btn btn-primary">Alıcı bilgilerini kaydet</button>
            </form>
        </details>
    @endif
    <dl class="row">
        <dt class="col-sm-4">Sipariş önceliği</dt><dd class="col-sm-8">{{ $entry->is_priority ? 'Öncelikli' : 'Normal' }}</dd>
        <dt class="col-sm-4">Teslimat türü</dt><dd class="col-sm-8">{{ \App\Support\Orders::DELIVERY_TYPES[$entry->delivery_type] ?? 'Belirtilmemiş' }}</dd>
        @if ($entry->delivery_type === 'address')
            <dt class="col-sm-4">Teslimat adresi</dt>
            <dd class="col-sm-8">
                @if ($entry->delivery_address !== null)
                    @php($address = json_decode($entry->delivery_address, false, 512, JSON_THROW_ON_ERROR))
                    @include('management.customers.address-snapshot')
                @else
                    Siparişe adres kaydedilmemiş.
                @endif
            </dd>
        @endif
        @if ($entry->preferred_date !== null)
            <dt class="col-sm-4">Tercih edilen teslimat</dt>
            <dd class="col-sm-8">
                {{ \Illuminate\Support\Carbon::parse($entry->preferred_date)->format('d/m/Y') }}
                @if ($entry->preferred_start !== null)
                    · {{ substr($entry->preferred_start, 0, 5) }} – {{ substr($entry->preferred_end, 0, 5) }}
                @endif
            </dd>
        @endif
        @if ($entry->recipient_name !== null)
            <dt class="col-sm-4">Alternatif teslim alacak kişi</dt><dd class="col-sm-8">{{ $entry->recipient_name }}</dd>
        @endif
        @if ($entry->recipient_phone !== null)
            <dt class="col-sm-4">Alternatif telefon</dt><dd class="col-sm-8">{{ $entry->recipient_phone }}</dd>
        @endif
        <dt class="col-sm-4">Sipariş toplamı (KDV dahil)</dt><dd class="col-sm-8">{{ $money($entry->total_cents) }}</dd>
        <dt class="col-sm-4">Depozito mahsubu</dt><dd class="col-sm-8">{{ $money($entry->offset_cents) }}</dd>
        <dt class="col-sm-4">Teslim edilen satış tutarı</dt><dd class="col-sm-8">{{ $money($entry->delivered_cents) }}</dd>
        <dt class="col-sm-4">Satışa uygulanan depozito</dt><dd class="col-sm-8">{{ $money($entry->applied_cents) }}</dd>
        <dt class="col-sm-4">Siparişe uygulanan tahsilat ve avans</dt><dd class="col-sm-8">{{ $money($entry->collected_cents) }}</dd>
    @if ($entry->returned_cents > 0)
        <dt class="col-sm-4">Cari borçtan düşülen ürün iadesi</dt><dd class="col-sm-8">{{ $money($entry->returned_cents) }}</dd>
    @endif
    @if ($entry->reserved_return_cents > 0)
        <dt class="col-sm-4">POS teyidi bekleyen mahsup</dt><dd class="col-sm-8">{{ $money($entry->reserved_return_cents) }}</dd>
    @endif
    @if ($entry->product_offset_cents > 0)
        <dt class="col-sm-4">Uygulanan ürün iadesi mahsubu</dt><dd class="col-sm-8">{{ $money($entry->applied_product_offset_cents) }}</dd>
        <dt class="col-sm-4">Teslimat bekleyen ürün iadesi mahsubu</dt><dd class="col-sm-8">{{ $money($entry->product_offset_cents - $entry->applied_product_offset_cents) }}</dd>
    @endif
    <dt class="col-sm-4">Teslim edilen satışın kalan borcu</dt><dd class="col-sm-8">{{ $money($entry->delivered_cents - $entry->applied_cents - $entry->collected_cents - $entry->returned_cents - $entry->applied_product_offset_cents) }}</dd>
    <dt class="col-sm-4">Kalan sipariş tutarı</dt><dd class="col-sm-8">{{ $money($entry->total_cents - $entry->offset_cents - $entry->collected_cents - $entry->returned_cents - $entry->product_offset_cents) }}</dd>
    </dl>
    @if ($canCollect)
        <a class="btn btn-outline-primary mb-3" href="{{ route('customers.account', [$company, $customer, 'order' => $entry->id]) }}">Bu sipariş için tahsilat kaydet</a>
    @endif
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Ürün</th><th scope="col">Sipariş adedi</th><th scope="col">Teslim edilen</th><th scope="col">Bekleyen</th><th scope="col">KDV hariç</th><th scope="col">KDV dahil</th></tr></thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr><td>{{ $line->id }}</td><td>{{ $line->product_name }}</td><td>{{ $line->quantity }}</td><td>{{ $line->delivered_quantity }}</td><td>{{ $line->quantity - $line->delivered_quantity }}</td><td>{{ $money($line->net_cents) }}</td><td>{{ $money($line->gross_cents) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($canDeliver)
        <details class="mb-4" @if ($errors->any()) open @endif>
            <summary>Teslimat kaydet</summary>
            @if ($warehouses->isEmpty())
                <p>Teslimat için önce bir depo tanımlayın.</p>
            @else
                <form class="row g-3 mt-1" method="post" action="{{ route('customers.orders.deliveries.store', [$company, $customer, $entry->id]) }}">
                    @csrf
                    <input type="hidden" name="operation" value="{{ old('operation', (string) \Illuminate\Support\Str::uuid()) }}">
                    <label class="col-md-5 form-label">Çıkış deposu
                        <select class="form-select" name="warehouse_id" required>
                            <option value="">Seçin</option>
                            @foreach ($warehouses as $warehouse)<option value="{{ $warehouse->id }}" @selected(old('warehouse_id') == $warehouse->id)>{{ $warehouse->name }}</option>@endforeach
                        </select>
                    </label>
                    @foreach ($lines as $line)
                        @php($remaining = $line->quantity - $line->delivered_quantity)
                        @if ($remaining > 0)
                            <label class="col-md-4 form-label">{{ $line->product_name }} ({{ $remaining }} bekliyor)
                                <input class="form-control" type="number" name="quantities[{{ $line->id }}]" min="0" max="{{ $remaining }}" value="{{ old('quantities.'.$line->id) }}">
                            </label>
                        @endif
                    @endforeach
                    <label class="col-md-6 form-label">Teslimat notu
                        <input class="form-control" name="note" maxlength="500" value="{{ old('note') }}">
                    </label>
                    <div class="col-12"><button class="btn btn-primary">Teslimatı kaydet</button></div>
                </form>
            @endif
        </details>
    @endif
    @if ($deliveries->isNotEmpty())
        <h2 class="h5">Teslimat geçmişi</h2>
        <a class="btn btn-outline-primary mb-3" href="{{ route('customers.orders.returns.index', [$company, $customer, $entry->id]) }}">Ürün iadeleri</a>
        <div class="table-responsive mb-3">
            <table class="table">
                <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">Çıkış deposu</th><th scope="col">Satış tutarı</th><th scope="col">Geçmiş</th></tr></thead>
                <tbody>
                    @foreach ($deliveries as $delivery)
                        <tr>
                            <td>{{ $delivery->id }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($delivery->delivered_on)->format('d.m.Y') }}</td>
                            <td>{{ $delivery->warehouse_name }}</td>
                            <td>{{ $money($delivery->gross_cents) }}</td>
                            <td><details>
                                <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                                <div>{{ $delivery->actor_name }} · {{ \Illuminate\Support\Carbon::parse($delivery->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                @if ($delivery->note)<div>{{ $delivery->note }}</div>@endif
                                @foreach ($deliveryLines->get($delivery->id, []) as $line)<div>{{ $line->product_name }} · {{ $line->quantity }} adet</div>@endforeach
                                @foreach ($deliveryOffsets->get($delivery->id, []) as $applied)
                                    <div>Ürün iadesi mahsubu {{ $money($applied->amount_cents) }} · {{ $applied->actor_name }} · {{ \Illuminate\Support\Carbon::parse($applied->applied_on)->format('d.m.Y') }}</div>
                                @endforeach
                            </details></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($deliveries->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $deliveries->previousPageUrl() }}">Önceki teslimatlar</a>@endif
    @if ($deliveries->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $deliveries->nextPageUrl() }}">Sonraki teslimatlar</a>@endif
    @if ($offsets->isNotEmpty())
        <h2 class="h5">Depozito mahsup kayıtları</h2>
        <ul>
            @foreach ($offsets as $offset)
                <li>İade {{ $offset->id }} · {{ $money($offset->order_offset_cents) }} · {{ \Illuminate\Support\Carbon::parse($offset->decided_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y') }}</li>
            @endforeach
        </ul>
    @endif
    @if ($offsets->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $offsets->previousPageUrl() }}">Önceki</a>@endif
    @if ($offsets->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $offsets->nextPageUrl() }}">Sonraki</a>@endif
    @if ($productOffsets->isNotEmpty())
        <h2 class="h5 mt-3">Ürün iadesi mahsup kayıtları</h2>
        @foreach ($productOffsets as $offset)
            <details class="mb-2">
                <summary><span aria-hidden="true">&#128339;</span> İade {{ $offset->order_product_return_id }} · {{ $money($offset->offset_cents) }}</summary>
                <div>{{ $offset->actor_name }} · {{ \Illuminate\Support\Carbon::parse($offset->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }} · {{ $offset->reason }}</div>
                <a href="{{ route('customers.orders.returns.index', [$company, $customer, $offset->source_order_id]) }}">Kaynak sipariş {{ $offset->source_order_id }}</a>
            </details>
        @endforeach
        @if ($productOffsets->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $productOffsets->previousPageUrl() }}">Önceki ürün iadeleri</a>@endif
        @if ($productOffsets->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $productOffsets->nextPageUrl() }}">Sonraki ürün iadeleri</a>@endif
    @endif
@endsection
