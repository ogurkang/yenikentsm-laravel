@extends('management.layout')
@section('title', 'Depo hareketleri')

@section('content')
    <a href="{{ route('stock.index', $company) }}">Depolara dön</a>
    <h1 class="h3 my-3">{{ $name }} · Stok hareketleri</h1>
    <a class="btn btn-outline-secondary mb-3" href="{{ route('stock.purchases.index', [$company, $warehouse]) }}">Mal alımları</a>
    <a class="btn btn-outline-secondary mb-3" href="{{ route('stock.counts.index', [$company, $warehouse]) }}">Depo sayımları</a>
    <a class="btn btn-outline-secondary mb-3" href="{{ route('stock.thresholds.warehouse', [$company, $warehouse]) }}">Depo stok eşikleri</a>
    @if ($criticalStockCount > 0)
        <p class="alert alert-warning" role="status">
            <a class="alert-link" href="{{ route('stock.thresholds.warehouse', ['company' => $company, 'warehouse' => $warehouse, 'kritik' => 1]) }}">
                Bu depoda {{ $criticalStockCount }} ürün kritik stok seviyesinde.
            </a>
        </p>
    @endif
    @if (session('status')) <p class="alert alert-success" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    <form class="row g-3 mb-4" method="post" action="{{ route('stock.record', [$company, $warehouse]) }}">
        @csrf
        <input type="hidden" name="operation" value="{{ old('operation', $operation) }}">
        <input type="hidden" name="shortage_operation" value="{{ old('shortage_operation', $shortageOperation) }}">
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="stock-direction">İşlem</label>
            <select class="form-select" id="stock-direction" name="direction">
                <option value="in">Stok girişi</option>
                <option value="out" @selected(old('direction') === 'out')>Stok çıkışı</option>
                <option value="transfer" @selected(old('direction') === 'transfer')>Depolar arası transfer</option>
                <option value="damage" @selected(old('direction') === 'damage')>Hasar çıkışı</option>
                <option value="waste" @selected(old('direction') === 'waste')>Fire çıkışı</option>
                <option value="opening" @selected(old('direction') === 'opening')>Açılış stoku</option>
            </select>
        </div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="stock-product">Ürün Sıra No</label>
            <input class="form-control" id="stock-product" name="product_id" type="number" min="1" value="{{ old('product_id') }}" required></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="stock-quantity">Adet</label>
            <input class="form-control" id="stock-quantity" name="quantity" type="number" min="1" max="1000000000" value="{{ old('quantity') }}" required></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="stock-unit-cost">Birim maliyet (giriş ve açılış)</label>
            <input class="form-control" id="stock-unit-cost" name="unit_cost" inputmode="decimal" maxlength="13" value="{{ old('unit_cost') }}"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="stock-destination">Hedef depo Sıra No (sadece transfer)</label>
            <input class="form-control" id="stock-destination" name="destination_id" type="number" min="1" value="{{ old('destination_id') }}"></div>
        <div class="col-sm-6 col-lg-6">
            <label class="form-label" for="stock-loss-reason">Gerekçe (hasar veya fire)</label>
            <input class="form-control" id="stock-loss-reason" name="loss_reason" maxlength="500" value="{{ old('loss_reason') }}">
        </div>
        <div class="col-sm-6 col-lg-6">
            <label class="form-label" for="stock-opening-note">Açılış notu (isteğe bağlı)</label>
            <input class="form-control" id="stock-opening-note" name="opening_note" maxlength="500" value="{{ old('opening_note') }}">
        </div>
        <div class="col-12"><button class="btn btn-primary">Hareketi kaydet</button></div>
        <details class="col-12" @if (old('shortage_reason') || $errors->has('shortage_reason')) open @endif>
            <summary>Eksi stok talebi</summary>
            <label class="form-label mt-2" for="shortage-reason">Fiilî çıkış gerekçesi</label>
            <textarea class="form-control mb-2" id="shortage-reason" name="shortage_reason" rows="2" maxlength="500">{{ old('shortage_reason') }}</textarea>
            <button class="btn btn-outline-primary" type="submit" formaction="{{ route('stock.shortages.store', [$company, $warehouse]) }}">Eksi stok talebi gönder</button>
        </details>
    </form>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Tarih</th><th scope="col">Ürün</th><th scope="col">İşlem</th><th scope="col">Adet</th><th scope="col">Toplam maliyet (TL)</th></tr></thead>
            <tbody>
                @forelse ($movements as $movement)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($movement->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i:s') }}</td>
                        <td>{{ $movement->product_name }}</td>
                        <td>
                            @if ($movement->supplier_return_id)
                                Tedarikçi iadesi · Sıra No {{ $movement->supplier_return_id }}
                                <a href="{{ route('stock.supplier_returns.index', ['company' => $company, 'warehouse' => $warehouse, 'purchase' => $movement->return_purchase_id, 'iade' => $movement->supplier_return_id]) }}" aria-label="Tedarikçi iadesi işlem geçmişi" title="İşlem geçmişi">&#128339;</a>
                            @elseif ($movement->purchase_id)
                                Mal alımı · Sıra No {{ $movement->purchase_id }}
                                <a href="{{ route('stock.purchases.show', [$company, $warehouse, $movement->purchase_id]) }}#islem-gecmisi" aria-label="Mal alımı işlem geçmişi" title="İşlem geçmişi">&#128339;</a>
                            @elseif ($movement->is_opening)
                                Açılış stoku <span class="text-body-secondary">· Sıra No {{ $movement->id }}</span>
                                <details>
                                    <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                                    <div>{{ $movement->opening_actor_name }}</div>
                                    @if ($movement->opening_note !== null) <div>{{ $movement->opening_note }}</div> @endif
                                </details>
                            @elseif ($movement->loss_type !== null)
                                {{ $movement->loss_type === 'damage' ? 'Hasar çıkışı' : 'Fire çıkışı' }}
                                <span class="text-body-secondary">· Sıra No {{ $movement->id }}</span>
                                <details>
                                    <summary><span aria-hidden="true">&#128339;</span> İşlem geçmişi</summary>
                                    <div>{{ $movement->loss_actor_name }}</div>
                                    <div>{{ $movement->loss_reason }}</div>
                                </details>
                            @elseif ($movement->count_id)
                                Sayım {{ $movement->direction === 'in' ? 'fazlası' : 'eksiği' }}
                                <span class="text-body-secondary">· Sıra No {{ $movement->count_id }}</span>
                            @elseif ($movement->product_return_id)
                                Müşteri ürün iadesi · İade {{ $movement->product_return_id }}
                                <details>
                                    <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                                    <div>Talep eden {{ $movement->return_requester }}</div>
                                    <div>Onaylayan {{ $movement->return_reviewer }} · {{ \Illuminate\Support\Carbon::parse($movement->return_decided_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}</div>
                                    <div>Orijinal stok girişi {{ $movement->return_original_receipt_id }}</div>
                                </details>
                            @elseif ($movement->delivery_id)
                                Sipariş teslimatı · Sipariş {{ $movement->sales_order_id }}
                                <details>
                                    <summary><span aria-hidden="true">&#128339;</span><span class="visually-hidden">İşlem geçmişi</span></summary>
                                    <div>Teslimat {{ $movement->delivery_id }} · {{ $movement->delivery_actor }}</div>
                                    @if ($movement->delivery_note)<div>{{ $movement->delivery_note }}</div>@endif
                                </details>
                            @elseif ($movement->transfer_id)
                                Transfer {{ $movement->direction === 'in' ? 'girişi' : 'çıkışı' }}
                                <span class="text-body-secondary">· Sıra No {{ $movement->transfer_id }}</span>
                            @else
                                {{ $movement->direction === 'in' ? 'Giriş' : 'Çıkış' }}
                            @endif
                        </td>
                        <td>{{ $movement->quantity }}</td><td>{{ str_replace('.', ',', (string) $movement->cost) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">Henüz stok hareketi yok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($movements->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $movements->previousPageUrl() }}">Önceki</a> @endif
    @if ($movements->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $movements->nextPageUrl() }}">Sonraki</a> @endif
@endsection
