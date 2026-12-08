@extends('management.layout')
@section('title', 'Siparişler')
@section('content')
    @php($money = static fn ($cents) => str_replace('.', ',', (string) \Brick\Math\BigDecimal::of((string) $cents)->multipliedBy('0.01')->toScale(2)).' TL')
    <a href="{{ route('customers.index', $company) }}">Müşterilere dön</a>
    <h1 class="h3 my-3">{{ $record->name }} · Siparişler</h1>
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
    @if ($canCreate)
        <details class="mb-4" @if ($errors->any()) open @endif>
            <summary>Sipariş ekle</summary>
            @if ($products->isEmpty())
                <p class="mt-2">Sipariş için önce etkin bir ürün tanımlayın.</p>
            @else
                <form class="mt-3" method="post" action="{{ route('customers.orders.store', [$company, $customer]) }}">
                    @csrf
                    <input type="hidden" name="operation" value="{{ old('operation', (string) \Illuminate\Support\Str::uuid()) }}">
                    <div class="row g-3 mb-3">
                        <label class="col-md-3 form-label">Sipariş kanalı
                            <select class="form-select" name="channel" required>
                                @foreach ($channels as $key => $label)<option value="{{ $key }}" @selected(old('channel') === $key)>{{ $label }}</option>@endforeach
                            </select>
                        </label>
                        <label class="col-md-3 form-label">Fiyat kanalı
                            <select class="form-select" name="price_channel" required>
                                <option value="retail">Perakende</option>
                                <option value="wholesale" @selected(old('price_channel') === 'wholesale')>Toptan</option>
                            </select>
                        </label>
                        <label class="col-md-6 form-label">Sipariş notu
                            <input class="form-control" name="note" maxlength="500" value="{{ old('note') }}">
                        </label>
                    </div>
                    <div class="row g-3 mb-3">
                        <label class="col-md-6 form-label">Alternatif teslim alacak kişi
                            <input class="form-control" name="recipient_name" maxlength="120" value="{{ old('recipient_name') }}">
                        </label>
                        <label class="col-md-6 form-label">Alternatif telefon
                            <input class="form-control" type="tel" name="recipient_phone" maxlength="25" value="{{ old('recipient_phone') }}">
                        </label>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="order-priority" name="is_priority" value="1" @checked(old('is_priority') == '1')>
                        <label class="form-check-label" for="order-priority">Öncelikli sipariş</label>
                    </div>
                    <fieldset class="mb-3">
                        <legend class="h6">Teslimat bilgileri</legend>
                        <div class="row g-3">
                            <label class="col-md-3 form-label">Teslimat türü
                                <select class="form-select" id="order-delivery-type" name="delivery_type" required>
                                    <option value="">Seçin</option>
                                    @foreach (\App\Support\Orders::DELIVERY_TYPES as $key => $label)
                                        <option value="{{ $key }}" @selected(old('delivery_type') === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="col-md-3 form-label">Teslimat tarihi (isteğe bağlı)
                                <input class="form-control" name="preferred_date" maxlength="10" placeholder="GG/AA/YYYY" title="GG/AA/YYYY veya GG.AA.YYYY" value="{{ old('preferred_date') }}">
                            </label>
                            <label class="col-md-3 form-label">Başlangıç saati
                                <input class="form-control" type="time" name="preferred_start" value="{{ old('preferred_start') }}">
                            </label>
                            <label class="col-md-3 form-label">Bitiş saati
                                <input class="form-control" type="time" name="preferred_end" value="{{ old('preferred_end') }}">
                            </label>
                        </div>
                    </fieldset>
                    <div class="mb-3" id="order-address-field">
                        <label class="form-label" for="order-address">Adrese teslim için müşteri adresi</label>
                        <select class="form-select" id="order-address" name="address_id">
                            <option value="">Adres seçin</option>
                            @foreach ($addresses as $address)
                                <option value="{{ $address->id }}" @selected(old('address_id') == $address->id)>{{ $address->label }} · {{ $address->district }} {{ $address->street }} @if ($address->building !== null) No: {{ $address->building }} @endif @if ($address->unit !== null) Daire: {{ $address->unit }} @endif</option>
                            @endforeach
                        </select>
                        @if ($addresses->isEmpty())
                            <a href="{{ route('customers.addresses.index', [$company, $customer]) }}">Kayıtlı adres yok. Müşteri adreslerine git</a>
                        @endif
                    </div>
                    <fieldset>
                        <legend class="h6">Ürünler</legend>
                        @for ($index = 0; $index < 5; $index++)
                            <div class="row g-2">
                                <label class="col-sm-8 col-md-5 form-label">Ürün <span class="visually-hidden">{{ $index + 1 }}</span>
                                    <select class="form-select" name="lines[{{ $index }}][product_id]" @if ($index === 0) required @endif>
                                        <option value="">Seçin</option>
                                        @foreach ($products as $product)<option value="{{ $product->id }}" @selected(old("lines.$index.product_id") == $product->id)>{{ $product->name }}</option>@endforeach
                                    </select>
                                </label>
                                <label class="col-sm-4 col-md-2 form-label">Adet <span class="visually-hidden">{{ $index + 1 }}</span>
                                    <input class="form-control" type="number" min="1" max="10000" name="lines[{{ $index }}][quantity]" value="{{ old("lines.$index.quantity") }}" @if ($index === 0) required @endif>
                                </label>
                            </div>
                        @endfor
                    </fieldset>
                    <button class="btn btn-primary mt-2">Siparişi kaydet</button>
                </form>
            @endif
        </details>
    @endif
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Tarih</th><th scope="col">Öncelik</th><th scope="col">Kanal</th><th scope="col">Toplam</th><th scope="col">Kalan</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($orders as $order)
                    <tr>
                        <td><a href="{{ route('customers.orders.show', [$company, $customer, $order->id]) }}">{{ $order->id }}</a>
                            @if ($order->had_shortage)<span class="badge text-bg-warning">Kabulde stok eksikti</span>@endif
                        </td>
                        <td>{{ \Illuminate\Support\Carbon::parse($order->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y') }}</td>
                        <td>@if ($order->is_priority)<strong>Öncelikli</strong>@else Normal @endif</td>
                        <td>{{ $channels[$order->channel] }}</td><td>{{ $money($order->total_cents) }}</td><td>{{ $money($order->total_cents - $order->offset_cents - $order->collected_cents - $order->returned_cents - $order->product_offset_cents) }}</td>
                        <td><details>
                            <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                            <div>{{ $order->actor_name }} · {{ \Illuminate\Support\Carbon::parse($order->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                            @if ($order->note)<div>{{ $order->note }}</div>@endif
                            @if ($order->is_priority)<div>Öncelikli olarak kaydedildi.</div>@endif
                        </details></td>
                    </tr>
                @empty
                    <tr><td colspan="7">Henüz sipariş yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($orders->previousPageUrl())<a class="btn btn-outline-secondary" href="{{ $orders->previousPageUrl() }}">Önceki</a>@endif
    @if ($orders->nextPageUrl())<a class="btn btn-outline-secondary" href="{{ $orders->nextPageUrl() }}">Sonraki</a>@endif
@endsection
