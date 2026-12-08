@extends('management.layout')
@section('title', 'Kritik stok eşikleri')

@section('content')
    @php($scopeRoute = $warehouse === null ? 'stock.thresholds.company' : 'stock.thresholds.warehouse')
    <a href="{{ $warehouse === null ? route('stock.index', $parameters) : route('stock.show', $parameters) }}">Stok ekranına dön</a>
    <h1 class="h3 my-3">{{ $name }} · Kritik stok eşikleri</h1>
    @if (session('status'))
        <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <ul class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif
    @if ($canUpdate)
        <form method="post" class="row g-3 my-3" action="{{ route($scopeRoute.'.update', $parameters) }}">
            @csrf
            <div class="col-sm-4">
                <label class="form-label" for="threshold-product">Ürün Sıra No</label>
                <input class="form-control" id="threshold-product" name="product_id" type="number" min="1" value="{{ old('product_id', $product ?: null) }}" required>
            </div>
            <div class="col-sm-4">
                <label class="form-label" for="threshold-quantity">Eşik (adet)</label>
                <input class="form-control" id="threshold-quantity" name="threshold" type="number" min="0" max="1000000000" value="{{ old('threshold') }}" aria-describedby="threshold-help">
                <small class="form-text" id="threshold-help">Eşiği kaldırmak için boş bırakın.</small>
            </div>
            <div class="col-12"><button class="btn btn-primary" type="submit">Eşiği kaydet</button></div>
        </form>
    @endif
    <a class="btn btn-outline-secondary mb-3" href="{{ route($scopeRoute, $criticalOnly ? $parameters : array_merge($parameters, ['kritik' => 1])) }}">
        {{ $criticalOnly ? 'Tüm eşikler' : 'Yalnızca kritik ürünler' }}
    </a>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Sıra No</th><th scope="col">Ürün</th><th scope="col">Mevcut adet</th><th scope="col">Eşik</th><th scope="col">Durum</th><th scope="col">Geçmiş</th></tr></thead>
            <tbody>
                @forelse ($thresholds as $row)
                    <tr>
                        <td>{{ $row->id }}</td><td>{{ $row->name }}</td><td>{{ $row->available_quantity }}</td><td>{{ $row->threshold }}</td>
                        <td>@if ($row->is_critical) <strong class="text-danger">Kritik</strong> @else Yeterli @endif</td>
                        <td><a href="{{ route($scopeRoute, array_merge($parameters, ['gecmis' => $row->id, 'kritik' => $criticalOnly ? 1 : null])) }}#esik-gecmisi" title="Eşik geçmişi" aria-label="{{ $row->name }} eşik geçmişi">&#128339;</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6">{{ $criticalOnly ? 'Kritik stok uyarısı yok.' : 'Tanımlı stok eşiği yok.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($thresholds->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $thresholds->previousPageUrl() }}">Önceki</a> @endif
    @if ($thresholds->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $thresholds->nextPageUrl() }}">Sonraki</a> @endif
    <form class="my-3" method="get" action="{{ route($scopeRoute, $parameters) }}#esik-gecmisi">
        <label class="form-label" for="threshold-history-product">Geçmiş için ürün Sıra No</label>
        <input class="form-control d-inline-block w-auto" id="threshold-history-product" type="number" name="gecmis" min="1" value="{{ $product ?: null }}" required>
        @if ($criticalOnly) <input type="hidden" name="kritik" value="1"> @endif
        <button class="btn btn-outline-secondary" type="submit">Geçmişi göster</button>
    </form>
    @if ($history)
        <section id="esik-gecmisi" class="mt-3">
            <h2 class="h5">Eşik geçmişi · Ürün Sıra No {{ $product }}</h2>
            <ul>
                @forelse ($history as $entry)
                    <li>{{ \Illuminate\Support\Carbon::parse($entry->recorded_at, 'UTC')->setTimezone('Europe/Istanbul')->format('d.m.Y H:i') }}
                        · {{ $entry->actor_name }} · {{ $entry->previous_threshold ?? 'Eşik yok' }} → {{ $entry->new_threshold ?? 'Eşik yok' }}</li>
                @empty
                    <li>Bu ürün için eşik değişikliği kaydı yok.</li>
                @endforelse
            </ul>
            @if ($history->previousPageUrl()) <a class="btn btn-outline-secondary" href="{{ $history->previousPageUrl() }}#esik-gecmisi">Önceki değişiklikler</a> @endif
            @if ($history->nextPageUrl()) <a class="btn btn-outline-secondary" href="{{ $history->nextPageUrl() }}#esik-gecmisi">Sonraki değişiklikler</a> @endif
        </section>
    @endif
@endsection
